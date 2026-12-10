<?php

declare(strict_types=1);

namespace QuietMetrics;

/**
 * Client de collecte Quiet Metrics : tracking 100 % côté serveur,
 * sans cookie d'identification ni de traçabilité.
 *
 * Compatible PHP >= 8.3, zéro dépendance (adoption maximale : mutualisés,
 * WordPress, vieux projets). Spec du payload : docs/05-api-et-sdk.md.
 *
 * Contrat : ne JAMAIS casser le site hôte. Tout échec est silencieux,
 * l'envoi est non bloquant (socket « write-and-forget », repli cURL 400 ms).
 *
 *     $qm = new Client('qm_pub_xxx', 'qm_sec_xxx');
 *     $qm->pageview();
 *     $qm->event('achat', ['montant' => 49]);
 */
final class Client implements Tracker
{
    /**
     * Marqueur d'exclusion, sous ce nom comme cookie et comme paramètre d'URL.
     *
     * Le seul écrit que Quiet Metrics fasse chez le visiteur à la demande de
     * la personne, et il sert à NE PAS compter. Voir isOptedOut() pour ce qui
     * le sépare d'un cookie d'identification ou de traçabilité.
     */
    public const OPT_OUT_MARKER = 'qm_ignore';

    /**
     * Durée de vie du marqueur : cinq ans, en secondes.
     *
     * La même que le max-age posé par le traceur JS
     * (packages/tracker-js/tracker.js) : un refus ne doit pas expirer d'un
     * côté avant l'autre selon le mode de suivi du site.
     */
    public const OPT_OUT_LIFETIME = 157680000;

    /**
     * Cookie de continuité de visite.
     *
     * Il vaut `1` chez tout le monde, donc il n'identifie personne : il dit
     * seulement qu'une visite est déjà en cours sur ce navigateur. Sans lui,
     * une empreinte visiteur qui change EN COURS DE VISITE (passage de la 4G
     * au wifi) fait compter la même personne comme deux visiteurs uniques le
     * même jour. Le hit le reporte dans la clé `c`.
     *
     * Il est posé ou rafraîchi à chaque hit mesuré, et JAMAIS chez quelqu'un
     * qui a posé le marqueur d'exclusion : on n'écrit rien chez une personne
     * qui a refusé la mesure.
     */
    public const VISIT_MARKER = 'qm_visit';

    /**
     * Durée de la fenêtre de visite : dix minutes, en secondes.
     *
     * Glissante, repoussée à chaque hit, et la même que le max-age posé par le
     * traceur JS (packages/tracker-js/tracker.js) : selon le mode de suivi du
     * site, une même visite ne doit pas se refermer à deux dates différentes.
     */
    public const VISIT_LIFETIME = 600;

    /**
     * Les seuls paramètres d'URL qui quittent le site mesuré.
     *
     * Ce sont exactement ceux que la plateforme lit (`webanalytics.tracking_params`) :
     * tout le reste était jeté à la réception, mais transitait jusque-là, y
     * compris les champs d'un formulaire envoyé en GET. Un test de la
     * plateforme, ForwardedQueryParamsContractTest, casse si les deux listes
     * divergent : un paramètre que la plateforme lirait sans que le SDK
     * l'envoie disparaîtrait en silence.
     */
    public const FORWARDED_QUERY_PARAMS = ['utm_source', 'utm_medium', 'utm_campaign', 'ref'];

    /**
     * Chemin où le site prouve à Quiet Metrics qu'il appartient bien au compte
     * qui l'a déclaré.
     *
     * L'onglet SEO de la plateforme explore le site, et elle refuse d'explorer
     * un domaine qui n'a pas apporté cette preuve : sans elle, n'importe quel
     * compte pourrait lancer un crawl sur le site d'un tiers en le déclarant
     * simplement comme le sien. Le chemin, la forme du JSON et le contexte du
     * HMAC forment un contrat avec la plateforme, au caractère près.
     */
    public const SITE_VERIFICATION_PATH = '/.well-known/quietmetrics.json';

    /**
     * Contexte du HMAC qui produit le jeton de vérification.
     *
     * Versionné (`:v1`) pour pouvoir changer de schéma un jour sans qu'un
     * ancien jeton reste valide. Il sépare aussi ce jeton de la signature des
     * hits, calculée avec la même clé secrète sur un tout autre message.
     */
    public const SITE_VERIFICATION_CONTEXT = 'quietmetrics-site-verification:v1';

    /**
     * Contexte du HMAC du jeton de preuve de rendu (voir newProofToken()).
     *
     * Versionné et distinct des deux autres usages de la clé secrète. Le
     * format du jeton est un contrat avec la plateforme, au caractère près.
     */
    public const PROOF_CONTEXT = 'quietmetrics-proof:v1';

    private string $publicKey;

    private ?string $secretKey;

    private string $endpoint;

    /** Délai max consenti à l'envoi (connexion comprise). */
    private int $timeoutMs;

    /** true : socket fire-and-forget ; false : cURL synchrone court. */
    private bool $async;

    /** Faire confiance à X-Forwarded-For/-Proto (app derrière un reverse proxy). */
    private bool $trustProxyHeaders;

    /** Servir le document de vérification du site (crawl SEO), éteint par défaut. */
    private bool $seoCrawl;

    /** @var array<string,mixed> */
    private array $defaults;

    /**
     * Option `seo_crawl` (false par défaut) : autorise l'onglet SEO de Quiet
     * Metrics à explorer le site, en servant la preuve de propriété sur
     * SITE_VERIFICATION_PATH (voir siteVerificationDocument()). Elle n'a
     * d'effet qu'avec une clé secrète.
     *
     * @param array{endpoint?:string,timeout_ms?:int,async?:bool,trust_proxy_headers?:bool,seo_crawl?:bool,defaults?:array} $options
     */
    public function __construct(string $publicKey, ?string $secretKey = null, array $options = [])
    {
        $this->publicKey = $publicKey;
        $this->secretKey = $secretKey;
        $this->endpoint = $options['endpoint'] ?? 'https://quietmetrics.dev/api/v1/collect';
        $this->timeoutMs = max(50, (int) ($options['timeout_ms'] ?? 400));
        $this->async = (bool) ($options['async'] ?? true);
        $this->trustProxyHeaders = (bool) ($options['trust_proxy_headers'] ?? false);
        $this->seoCrawl = (bool) ($options['seo_crawl'] ?? false);
        $this->defaults = $options['defaults'] ?? [];
    }

    /**
     * Page vue. Le contexte (URL, referrer, IP et User-Agent du visiteur,
     * langue) est déduit de la requête HTTP courante, surchargeable :
     * pageview(['url' => …, 'ip' => …]).
     *
     * `proof` : le jeton de preuve de rendu écrit dans la page (newProofToken()).
     *
     * @param array{url?:string,referrer?:string,ip?:string,ua?:string,lang?:string,ts?:int,visit?:bool,proof?:?string} $overrides
     */
    public function pageview(array $overrides = []): void
    {
        $this->send('pageview', null, [], $overrides);
    }

    /**
     * Shared rule for automatic server tracking: a rendered HTML document,
     * including error pages, but never redirects, empty responses or downloads.
     * Manual pageview() calls remain under the application's control.
     */
    public static function isHtmlPageResponse(string $method, int $status, ?string $contentType, ?string $disposition = null): bool
    {
        $mime = strtolower(trim(explode(';', $contentType ?? '')[0]));
        $dispositionType = strtolower(trim(explode(';', $disposition ?? '')[0]));

        return $method === 'GET'
            && (($status >= 200 && $status < 300) || ($status >= 400 && $status < 600))
            && !in_array($status, [204, 205], true)
            && in_array($mime, ['text/html', 'application/xhtml+xml'], true)
            && $dispositionType !== 'attachment';
    }

    /**
     * Événement personnalisé : event('inscription', ['plan' => 'pro']).
     * $props : valeurs scalaires uniquement, ≤ 30 clés (tronqué côté serveur).
     *
     * @param array<string,scalar|null> $props
     * @param array{url?:string,referrer?:string,ip?:string,ua?:string,lang?:string,ts?:int,visit?:bool} $overrides
     */
    public function event(string $name, array $props = [], array $overrides = []): void
    {
        $this->send('event', $name, $props, $overrides);
    }

    /**
     * Un jeton de preuve de rendu neuf, ou null sans clé secrète ou sans
     * clé publique (le traceur ne saurait pas à quel site le renvoyer).
     *
     *     <ts>.<nonce>.<mac>   (60 caractères)
     *     mac = 32 premiers hex de HMAC-SHA256("quietmetrics-proof:v1|<ts>|<nonce>", clé secrète)
     *
     * Option du site, jamais le défaut : le gabarit écrit le jeton dans la
     * page (proofTag()) et la page vue serveur le porte (`proof`). Quand le
     * navigateur charge la page, le traceur le renvoie : la page vue est alors
     * « confirmée par le navigateur ». Le jeton est aléatoire, n'est écrit
     * nulle part chez le visiteur et vaut dix minutes.
     *
     * Un jeton neuf à chaque appel, sans état dans le client : sous Octane,
     * RoadRunner ou FrankenPHP, le client est partagé entre les requêtes.
     */
    public function newProofToken(): ?string
    {
        if ($this->secretKey === null || $this->secretKey === '' || $this->publicKey === '') {
            return null;
        }

        $ts = (string) time();
        $nonce = bin2hex(random_bytes(8));

        return $ts . '.' . $nonce . '.' . substr(hash_hmac('sha256', self::PROOF_CONTEXT . '|' . $ts . '|' . $nonce, $this->secretKey), 0, 32);
    }

    /**
     * La balise qui renvoie le jeton depuis le navigateur : le traceur en
     * mode `confirm`, qui n'envoie ni page vue, ni événement, ni cookie.
     * Servi par l'origine de l'endpoint de collecte. Chaîne vide sans clé
     * publique : aucun script chargé pour rien.
     */
    public function proofTag(string $token): string
    {
        if ($this->publicKey === '') {
            return '';
        }

        $origin = self::origin($this->endpoint) ?? 'https://quietmetrics.dev';
        $attribute = static function (string $value): string {
            return htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE | ENT_HTML5, 'UTF-8');
        };

        return '<script defer src="' . $attribute($origin . '/qm.js') . '" data-site="' . $attribute($this->publicKey)
            . '" data-mode="confirm" data-proof="' . $attribute($token) . '"></script>';
    }

    /**
     * Le document JSON que le site sert sur SITE_VERIFICATION_PATH, ou null
     * quand il ne doit rien servir.
     *
     *     {"site_verification":["<jeton>"]}
     *
     * Le jeton est le HMAC-SHA256 de SITE_VERIFICATION_CONTEXT par la clé
     * SECRÈTE, en hexadécimal minuscule. La clé secrète et pas la clé
     * publique : la publique est lisible dans le HTML de toute page mesurée
     * en mode script, n'importe qui pourrait donc publier le jeton qu'elle
     * donnerait. Seul qui détient la secrète, donc le compte qui a déclaré le
     * site, peut produire celui-ci. Le HMAC ne la révèle pas pour autant : le
     * document est public, la clé ne quitte jamais le serveur.
     *
     * null tant que l'option `seo_crawl` n'est pas activée, et sans clé
     * secrète : un site qui n'a rien demandé ne doit rien exposer, et le
     * chemin retombe alors sur ce que l'application hôte y sert (son 404,
     * le plus souvent). Sans ce document, la plateforme n'explore pas le site.
     */
    public function siteVerificationDocument(): ?string
    {
        if (!$this->seoCrawl || $this->secretKey === null || $this->secretKey === '') {
            return null;
        }

        $document = json_encode(
            ['site_verification' => [hash_hmac('sha256', self::SITE_VERIFICATION_CONTEXT, $this->secretKey)]],
            JSON_UNESCAPED_SLASHES
        );

        return $document !== false ? $document : null;
    }

    /**
     * Sert le document de vérification si la requête courante le demande,
     * pour les sites en PHP nu (et le plugin WordPress) qui n'ont pas de
     * routeur où le déclarer.
     *
     * Ne répond qu'à un GET ou un HEAD sur SITE_VERIFICATION_PATH exactement,
     * la chaîne de requête mise à part. Dans tous les autres cas, et tant que
     * siteVerificationDocument() vaut null, rien n'est émis et la méthode
     * rend false : la requête continue comme si le SDK n'existait pas.
     *
     * À appeler TÔT, avant toute sortie. Quand elle rend true, la réponse est
     * complète et l'appelant doit s'arrêter là (`exit`). Les en-têtes ne sont
     * posés que s'il est encore temps, pour ne jamais faire apparaître
     * d'avertissement PHP dans la page hôte.
     *
     * Lit les superglobales : réservée comme handleOptOutRequest() aux
     * intégrations sans objet Request. Laravel et Symfony répondent depuis
     * leur propre pile, avec siteVerificationDocument().
     */
    public function serveSiteVerification(): bool
    {
        $method = isset($_SERVER['REQUEST_METHOD']) && \is_string($_SERVER['REQUEST_METHOD'])
            ? strtoupper($_SERVER['REQUEST_METHOD'])
            : '';
        if ($method !== 'GET' && $method !== 'HEAD') {
            return false;
        }

        $uri = $_SERVER['REQUEST_URI'] ?? null;
        if (!\is_string($uri) || parse_url($uri, PHP_URL_PATH) !== self::SITE_VERIFICATION_PATH) {
            return false;
        }

        $document = $this->siteVerificationDocument();
        if ($document === null) {
            return false;
        }

        if (!headers_sent()) {
            http_response_code(200);
            header('Content-Type: application/json; charset=utf-8');
            // Jamais mis en cache : couper l'option ou changer de clé doit
            // prendre effet au prochain passage de la plateforme.
            header('Cache-Control: no-store');
        }

        if ($method !== 'HEAD') {
            echo $document;
        }

        return true;
    }

    /**
     * @param array<string,scalar|null> $props
     * @param array<string,mixed>       $overrides
     */
    private function send(string $type, ?string $name, array $props, array $overrides): void
    {
        try {
            if ($this->publicKey === '') {
                return; // clé absente (env non configuré) : aucun hit ne partirait
                        // valide, on économise la requête sur chaque page.
            }

            $ctx = array_merge($this->requestContext(), $this->defaults, $overrides);

            // Minimisé ICI, point de passage de tout hit : contexte déduit,
            // surcharges manuelles, ponts Laravel et Symfony, plugin WordPress.
            $url = isset($ctx['url']) && \is_string($ctx['url']) ? self::minimizeUrl($ctx['url']) : null;
            $referrer = isset($ctx['referrer']) && \is_string($ctx['referrer']) ? self::minimizeReferrer($ctx['referrer']) : null;

            $payload = [
                'k' => $this->publicKey,
                't' => $type,
                // mbstring n'est pas garanti partout (zéro dépendance) ; repli
                // substr acceptable : les noms d'événements de la spec sont ASCII.
                'n' => $name !== null
                    ? (\function_exists('mb_substr') ? mb_substr($name, 0, 120) : substr($name, 0, 120))
                    : null,
                'u' => $url,
                'r' => $referrer,
                'l' => $ctx['lang'] ?? null,
                'p' => $props !== [] ? $props : null,
                // Continuité de visite : `1` quand une visite était déjà en
                // cours sur ce navigateur AU MOMENT du hit, absent sinon.
                // Jamais `0` : la clé est optionnelle comme les autres.
                'c' => !empty($ctx['visit']) ? 1 : null,
                // En mode signé, l'IP/UA du VISITEUR font foi (pas ceux du
                // serveur qui exécute ce SDK) ; ignorés sans signature valide.
                'ip' => $ctx['ip'] ?? null,
                'ua' => $ctx['ua'] ?? null,
                'ts' => $ctx['ts'] ?? time(),
                // Preuve de rendu : une page vue seulement, jamais un événement.
                'pr' => $type === 'pageview' && isset($ctx['proof']) && \is_string($ctx['proof']) ? $ctx['proof'] : null,
            ];
            $payload = array_filter($payload, static function ($v): bool {
                return $v !== null && $v !== '';
            });

            if (!isset($payload['u'])) {
                return; // rien d'exploitable (CLI sans override) : abandon silencieux
            }

            $body = json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
            if ($body === false || strlen($body) > 4096) {
                return;
            }

            $headers = ['Content-Type: application/json'];
            if ($this->secretKey !== null) {
                $ts = (string) time();
                $headers[] = 'X-QM-Timestamp: ' . $ts;
                $headers[] = 'X-QM-Signature: ' . hash_hmac('sha256', $ts . '.' . $body, $this->secretKey);
            }

            if (!($this->async && $this->sendSocket($body, $headers))) {
                $this->sendCurl($body, $headers);
            }
        } catch (\Throwable $e) {
            // Silencieux par contrat : l'analytics ne casse jamais le site hôte.
        }
    }

    /**
     * Le client annonce-t-il un préchargement plutôt qu'une visite ?
     *
     * Quand le visiteur tape une adresse, Chrome charge fréquemment la page à
     * l'avance : une vraie requête GET qui renvoie un vrai 200, mais qu'aucun
     * humain ne voit tant que la navigation n'est pas confirmée. Mesurée côté
     * serveur elle fabriquait une page vue, parfois un visiteur, et restait
     * invisible pour un traceur JS puisqu'une page préchargée n'exécute pas
     * ses scripts avant activation. C'est une source d'écart entre les deux
     * méthodes, et elle penche toujours du même côté.
     *
     * Trois en-têtes couvrent le parc : `Sec-Purpose` (forme actuelle,
     * `prefetch` ou `prefetch;prerender`), `Purpose` (Chrome plus ancien) et
     * `X-Moz` (Firefox).
     *
     * La VALEUR est lue, et pas la seule présence de l'en-tête : `Sec-Purpose`
     * est un en-tête structuré dont la spécification prévoit d'autres jetons,
     * et se contenter de sa présence ferait disparaître des visites réelles au
     * premier que le navigateur ajoutera.
     *
     * Publique et statique parce que les intégrations Laravel et Symfony
     * doivent poser la même question SANS passer par les superglobales : sous
     * Octane, RoadRunner ou FrankenPHP, `$_SERVER` peut appartenir à une
     * requête précédente.
     */
    public static function announcesPrefetch(?string ...$headerValues): bool
    {
        foreach ($headerValues as $value) {
            if ($value === null) {
                continue;
            }
            $value = strtolower($value);
            if (str_contains($value, 'prefetch') || str_contains($value, 'prerender')) {
                return true;
            }
        }

        return false;
    }

    /**
     * L'URL réduite à ce que la plateforme lit : origine, chemin, et les seuls
     * paramètres de FORWARDED_QUERY_PARAMS, dans leur ordre et leur encodage
     * d'origine.
     *
     * Le fragment part aussi : un serveur ne le reçoit jamais, seule une
     * surcharge manuelle pourrait en porter un, et il y logerait un jeton
     * (`#access_token=`) plus souvent qu'une route. Les identifiants de
     * connexion (`user:pass@`) partent avec lui.
     *
     * La clé est comparée décodée (`utm%5Fsource` vaut `utm_source`), la paire
     * est recopiée telle quelle. Une clé en tableau (`utm_source[]`) ne passe
     * pas : la plateforme ne lit que des chaînes.
     *
     * Publique et statique pour la même raison qu'announcesPrefetch() : la
     * règle est une, et les intégrations doivent pouvoir la citer.
     *
     * @return string|null null si l'URL n'a pas d'hôte : la plateforme la
     *                     refuserait, et send() abandonne en silence
     */
    public static function minimizeUrl(string $url): ?string
    {
        $origin = self::origin($url);
        if ($origin === null) {
            return null;
        }

        $parts = parse_url($url);
        $path = isset($parts['path']) && $parts['path'] !== '' ? $parts['path'] : '/';

        $kept = [];
        foreach (explode('&', $parts['query'] ?? '') as $pair) {
            if ($pair === '') {
                continue;
            }
            $key = urldecode(explode('=', $pair, 2)[0]);
            if (\in_array($key, self::FORWARDED_QUERY_PARAMS, true)) {
                $kept[] = $pair;
            }
        }

        return $origin . $path . ($kept !== [] ? '?' . implode('&', $kept) : '');
    }

    /**
     * Le référent réduit à son origine suivie de `/`.
     *
     * La plateforme n'en lit que l'hôte (canal, domaine référent, blocage).
     * Le chemin et la requête ne servaient à rien, et le référent d'une page
     * interne porte souvent l'URL entière de la page précédente, formulaire
     * compris.
     */
    public static function minimizeReferrer(?string $referrer): ?string
    {
        if ($referrer === null || $referrer === '') {
            return null;
        }

        $origin = self::origin($referrer);

        return $origin !== null ? $origin . '/' : null;
    }

    /** `scheme://hôte[:port]`, ou null quand l'URL n'a pas d'hôte. */
    private static function origin(string $url): ?string
    {
        $parts = parse_url($url);
        if ($parts === false || !isset($parts['scheme'], $parts['host']) || $parts['host'] === '') {
            return null;
        }

        return $parts['scheme'] . '://' . $parts['host'] . (isset($parts['port']) ? ':' . $parts['port'] : '');
    }

    /**
     * La personne a-t-elle posé le marqueur d'exclusion ?
     *
     * `qm_ignore=1` est le marqueur de refus : la personne le pose elle-même
     * en visitant n'importe quelle URL du site avec `?qm_ignore=1`, et le
     * retire avec `?qm_ignore=0`. Il ne contient AUCUN identifiant, n'est
     * JAMAIS transmis à Quiet Metrics, et n'existe que pour ARRÊTER la mesure.
     * C'est ce qui le sépare d'un cookie d'identification ou de traçabilité,
     * et ce qui l'exempte de consentement.
     *
     * Seule la valeur `1` exclut, comme la lit le traceur JS. Se contenter de
     * la PRÉSENCE du cookie ferait disparaître des visites réelles :
     * `qm_ignore=0` est justement ce qu'écrit un retrait, et un cookie vidé
     * par un intermédiaire n'est pas un refus.
     *
     * Publique et statique parce que les intégrations Laravel et Symfony
     * doivent poser la même question SANS passer par les superglobales : sous
     * Octane, RoadRunner ou FrankenPHP, `$_COOKIE` peut appartenir à une
     * requête précédente.
     */
    public static function isOptedOut(?string $cookieValue): bool
    {
        return $cookieValue === '1';
    }

    /**
     * Que demande l'URL au sujet du marqueur d'exclusion ?
     *
     * Toute valeur autre que `1` et `0` ne dit rien plutôt que de valoir un
     * retrait : un `?qm_ignore=` tronqué par un partage de lien ne doit pas
     * remettre dans la mesure quelqu'un qui en était sorti.
     *
     * @param string|null $queryValue valeur du paramètre `qm_ignore` de l'URL
     *
     * @return bool|null true : poser le marqueur ; false : le retirer ;
     *                   null : l'URL ne dit rien, un refus déjà posé reste intact
     */
    public static function optOutSignal(?string $queryValue): ?bool
    {
        if ($queryValue === '1') {
            return true;
        }

        if ($queryValue === '0') {
            return false;
        }

        return null;
    }

    /**
     * Pose ou retire le marqueur d'exclusion demandé par l'URL courante,
     * en lisant `$_GET` et en écrivant un cookie propriétaire.
     *
     * À appeler TÔT dans la requête, AVANT tout envoi de sortie : poser un
     * cookie écrit un en-tête HTTP, et il est trop tard une fois le corps de
     * la page commencé. Si la sortie a déjà commencé, l'en-tête est abandonné
     * en silence plutôt que de faire apparaître un avertissement PHP dans la
     * page hôte (contrat : ne JAMAIS casser le site hôte).
     *
     * `$_COOKIE` est mis à jour dans le processus en plus de l'en-tête, pour
     * qu'un isOptedOut() ultérieur dans la MÊME requête voie la décision : la
     * page qui pose le refus ne se compte donc pas elle-même, exactement comme
     * le traceur JS qui relit son propre cookie avant de décider.
     *
     * Réservée aux intégrations sans objet Request (WordPress, PHP nu) :
     * Laravel et Symfony traitent le même signal sur leur Request et leur
     * Response, là où `setcookie()` n'écrirait pas dans la bonne réponse sous
     * un serveur à processus persistants.
     */
    public static function handleOptOutRequest(): void
    {
        $queryValue = isset($_GET[self::OPT_OUT_MARKER]) && \is_string($_GET[self::OPT_OUT_MARKER])
            ? $_GET[self::OPT_OUT_MARKER]
            : null;

        $signal = self::optOutSignal($queryValue);
        if ($signal === null) {
            return;
        }

        if (!headers_sent()) {
            // `secure` d'après $_SERVER['HTTPS'] seul : X-Forwarded-Proto n'est
            // pas lu ici, faute d'instance pour dire si le proxy est de
            // confiance. Un en-tête falsifié poserait un cookie Secure qu'un
            // site en http ne pourrait pas stocker, et le refus serait
            // silencieusement perdu ; l'oublier ne coûte qu'un cran de rigueur.
            $https = $_SERVER['HTTPS'] ?? '';

            setcookie(self::OPT_OUT_MARKER, $signal ? '1' : '', [
                'expires' => $signal ? time() + self::OPT_OUT_LIFETIME : 1,
                'path' => '/',
                'secure' => $https !== '' && $https !== 'off',
                // Lisible par le traceur JS à dessein : c'est le même marqueur
                // pour les deux modes de suivi, une seule visite doit couvrir
                // le mode script comme le mode serveur.
                'httponly' => false,
                'samesite' => 'Lax',
            ]);
        }

        if ($signal) {
            $_COOKIE[self::OPT_OUT_MARKER] = '1';
        } else {
            unset($_COOKIE[self::OPT_OUT_MARKER]);
        }
    }

    /**
     * Une visite était-elle déjà en cours sur ce navigateur ?
     *
     * `qm_visit=1` est une valeur constante, la même chez tout le monde : elle
     * ne distingue personne, elle dit qu'un hit est déjà parti d'ici il y a
     * moins de dix minutes. C'est ce qui permet de ne pas compter deux
     * visiteurs uniques quand l'empreinte change en cours de visite.
     *
     * Seule la valeur `1` compte, comme l'écrit le traceur JS. Se contenter de
     * la PRÉSENCE du cookie ferait passer pour une même visite tout ce qu'un
     * intermédiaire laisse traîner sous ce nom, et recollerait alors deux
     * personnes en une : l'erreur inverse de celle que ce cookie corrige.
     *
     * Publique et statique pour la même raison qu'isOptedOut() : Laravel et
     * Symfony doivent poser la question SANS passer par les superglobales.
     */
    public static function hasVisit(?string $cookieValue): bool
    {
        return $cookieValue === '1';
    }

    /**
     * Ouvre ou prolonge la fenêtre de visite pour la requête courante, et dit
     * si elle était déjà ouverte AVANT.
     *
     * L'ordre n'est pas négociable : la réponse décrit l'état au moment du
     * hit, sans quoi le hit qui suit se déclarerait toujours en continuité,
     * puisque c'est lui-même qui vient d'ouvrir la fenêtre.
     *
     * `$_COOKIE` n'est PAS mis à jour, à l'inverse de handleOptOutRequest() :
     * l'envoi part plus tard dans la requête (sur `shutdown` côté WordPress)
     * et doit lire l'état d'avant, pas celui qu'on vient d'écrire.
     *
     * Rien n'est écrit chez quelqu'un qui a posé le marqueur d'exclusion. Les
     * appelants ne devraient déjà appeler cette méthode que pour un hit
     * mesuré, et un hit ne part pas pour une personne exclue : cette garde
     * tient même si un appelant l'oublie.
     *
     * À appeler AVANT tout envoi de sortie, comme handleOptOutRequest(), et
     * réservée comme elle aux intégrations sans objet Request (WordPress, PHP
     * nu) : sous un serveur à processus persistants, `setcookie()` n'écrirait
     * pas dans la bonne réponse.
     */
    public static function handleVisitRequest(): bool
    {
        $marker = $_COOKIE[self::OPT_OUT_MARKER] ?? null;
        if (self::isOptedOut(\is_string($marker) ? $marker : null)) {
            return false;
        }

        $visit = $_COOKIE[self::VISIT_MARKER] ?? null;
        $ongoing = self::hasVisit(\is_string($visit) ? $visit : null);

        if (!headers_sent()) {
            // `secure` d'après $_SERVER['HTTPS'] seul, pour la même raison que
            // le marqueur d'exclusion : sans instance, rien ne dit ici si le
            // proxy est de confiance.
            $https = $_SERVER['HTTPS'] ?? '';

            setcookie(self::VISIT_MARKER, '1', [
                'expires' => time() + self::VISIT_LIFETIME,
                'path' => '/',
                'secure' => $https !== '' && $https !== 'off',
                // Lisible par le traceur JS à dessein : les deux modes de
                // suivi partagent la même fenêtre de visite, sinon le mode
                // « les deux » du plugin WordPress en ouvrirait deux.
                'httponly' => false,
                'samesite' => 'Lax',
            ]);
        }

        return $ongoing;
    }

    /**
     * Contexte déduit de la requête courante (vide en CLI, vide aussi quand la
     * requête est un préchargement ou vient d'une personne qui a posé le
     * marqueur d'exclusion : dans ces cas il n'y a pas de visite à rapporter,
     * et `send()` abandonne faute d'URL exploitable).
     *
     * @return array<string,mixed>
     */
    private function requestContext(): array
    {
        if (PHP_SAPI === 'cli' && !isset($_SERVER['REQUEST_URI'])) {
            return [];
        }

        if (self::announcesPrefetch(
            $_SERVER['HTTP_SEC_PURPOSE'] ?? null,
            $_SERVER['HTTP_PURPOSE'] ?? null,
            $_SERVER['HTTP_X_MOZ'] ?? null,
        )) {
            return [];
        }

        // Le refus de la personne, lu sur son cookie : la mesure s'arrête ici.
        $marker = $_COOKIE[self::OPT_OUT_MARKER] ?? null;
        if (self::isOptedOut(\is_string($marker) ? $marker : null)) {
            return [];
        }

        $https = ($_SERVER['HTTPS'] ?? '') !== '' && $_SERVER['HTTPS'] !== 'off';
        if ($this->trustProxyHeaders && isset($_SERVER['HTTP_X_FORWARDED_PROTO'])) {
            $https = $_SERVER['HTTP_X_FORWARDED_PROTO'] === 'https';
        }
        $host = $_SERVER['HTTP_HOST'] ?? null;
        $uri = $_SERVER['REQUEST_URI'] ?? '/';

        $ip = $_SERVER['REMOTE_ADDR'] ?? null;
        if ($this->trustProxyHeaders && isset($_SERVER['HTTP_X_FORWARDED_FOR'])) {
            $first = trim(explode(',', $_SERVER['HTTP_X_FORWARDED_FOR'])[0]);
            if (filter_var($first, FILTER_VALIDATE_IP) !== false) {
                $ip = $first;
            }
        }

        $lang = null;
        if (isset($_SERVER['HTTP_ACCEPT_LANGUAGE'])) {
            $lang = substr(trim(explode(',', $_SERVER['HTTP_ACCEPT_LANGUAGE'])[0]), 0, 5);
        }

        // Visite déjà en cours sur ce navigateur, lue sur le cookie reçu. Les
        // ponts Laravel et Symfony surchargent `visit` depuis leur Request :
        // sous un worker persistant, `$_COOKIE` peut appartenir à la requête
        // précédente et recollerait deux visiteurs en un.
        $visit = $_COOKIE[self::VISIT_MARKER] ?? null;

        return [
            'url' => $host !== null ? sprintf('%s://%s%s', $https ? 'https' : 'http', $host, $uri) : null,
            'referrer' => $_SERVER['HTTP_REFERER'] ?? null,
            'ip' => $ip,
            'ua' => $_SERVER['HTTP_USER_AGENT'] ?? null,
            'lang' => $lang,
            'visit' => self::hasVisit(\is_string($visit) ? $visit : null),
        ];
    }

    /**
     * Envoi fire-and-forget : on écrit la requête HTTP dans la socket et on
     * raccroche sans lire la réponse (~1 ms perçu par la page).
     *
     * @param list<string> $headers
     */
    private function sendSocket(string $body, array $headers): bool
    {
        $parts = parse_url($this->endpoint);
        if ($parts === false || !isset($parts['host'])) {
            return false;
        }
        $tls = ($parts['scheme'] ?? 'https') === 'https';
        $port = $parts['port'] ?? ($tls ? 443 : 80);
        $path = ($parts['path'] ?? '/') . (isset($parts['query']) ? '?' . $parts['query'] : '');

        $errno = 0;
        $errstr = '';
        $fp = @fsockopen(
            ($tls ? 'ssl://' : '') . $parts['host'],
            $port,
            $errno,
            $errstr,
            $this->timeoutMs / 1000
        );
        if ($fp === false) {
            return false;
        }

        $request = 'POST ' . $path . " HTTP/1.1\r\n"
            . 'Host: ' . $parts['host'] . "\r\n"
            . implode("\r\n", $headers) . "\r\n"
            . 'Content-Length: ' . strlen($body) . "\r\n"
            . "Connection: close\r\n\r\n"
            . $body;

        stream_set_timeout($fp, 0, $this->timeoutMs * 1000);
        @fwrite($fp, $request);
        @fclose($fp);

        return true;
    }

    /**
     * Repli cURL (sockets sortants désactivés chez certains mutualisés).
     *
     * @param list<string> $headers
     */
    private function sendCurl(string $body, array $headers): void
    {
        if (!\function_exists('curl_init')) {
            return;
        }
        $ch = curl_init($this->endpoint);
        if ($ch === false) {
            return;
        }
        curl_setopt_array($ch, [
            CURLOPT_POST => true,
            CURLOPT_POSTFIELDS => $body,
            CURLOPT_HTTPHEADER => $headers,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_CONNECTTIMEOUT_MS => $this->timeoutMs,
            CURLOPT_TIMEOUT_MS => $this->timeoutMs,
            CURLOPT_NOSIGNAL => true,
        ]);
        @curl_exec($ch);
    }
}

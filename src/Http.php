<?php
declare(strict_types=1);

namespace StartMe;

/**
 * Client HTTP sortant protégé contre le SSRF.
 *
 * - schémas http/https uniquement ;
 * - l'hôte est résolu côté PHP, toutes les IP doivent être publiques,
 *   puis l'IP vérifiée est « épinglée » (CURLOPT_RESOLVE) pour empêcher le DNS rebinding ;
 * - les redirections sont suivies manuellement et chaque saut est revérifié ;
 * - timeouts courts et taille de réponse plafonnée.
 */
final class Http
{
    /** Plages refusées (en plus des drapeaux NO_PRIV/NO_RES de filter_var). */
    private const BLOCKED_CIDRS = [
        '0.0.0.0/8', '10.0.0.0/8', '100.64.0.0/10', '127.0.0.0/8', '169.254.0.0/16', '172.16.0.0/12',
        '192.0.0.0/24', '192.0.2.0/24', '192.168.0.0/16', '198.18.0.0/15', '198.51.100.0/24',
        '203.0.113.0/24', '224.0.0.0/4', '240.0.0.0/4',
        '::/128', '::1/128', '::ffff:0:0/96', '64:ff9b::/96', '100::/64', '2001:db8::/32',
        'fc00::/7', 'fe80::/10', 'ff00::/8',
    ];

    /**
     * Télécharge une URL. Retourne ['status', 'body', 'type', 'url'] ou lève FetchException.
     */
    public static function get(string $url, int $maxBytes, string $accept = '*/*'): array
    {
        $maxRedirects = (int) App::config('http_max_redirects');
        for ($hop = 0; $hop <= $maxRedirects; $hop++) {
            $res = self::request($url, $maxBytes, $accept);
            if ($res['status'] >= 300 && $res['status'] < 400 && $res['location'] !== null) {
                $url = self::resolveUrl($url, $res['location']);
                continue;
            }
            if ($res['status'] >= 400) {
                throw new FetchException('HTTP ' . $res['status']);
            }
            unset($res['location']);
            $res['url'] = $url;
            return $res;
        }
        throw new FetchException('Trop de redirections');
    }

    private static function request(string $url, int $maxBytes, string $accept): array
    {
        $parts = parse_url($url);
        $scheme = strtolower($parts['scheme'] ?? '');
        $host = $parts['host'] ?? '';
        if (!in_array($scheme, ['http', 'https'], true) || $host === '') {
            throw new FetchException('Schéma ou hôte refusé');
        }
        $port = (int) ($parts['port'] ?? ($scheme === 'https' ? 443 : 80));
        $ip = self::resolvePublic(trim($host, '[]'));
        if (filter_var(trim($host, '[]'), FILTER_VALIDATE_IP)) {
            $ip = null; // IP littérale : rien à épingler
        }

        $driver = (string) (App::config('http_driver') ?: 'auto');
        if ($driver === 'stream' || ($driver === 'auto' && !function_exists('curl_init'))) {
            return self::requestStream($url, $parts, $ip, $maxBytes, $accept);
        }

        $body = '';
        $tooBig = false;
        $location = null;
        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => false,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_CONNECTTIMEOUT => (int) App::config('http_timeout'),
            CURLOPT_TIMEOUT        => (int) App::config('http_timeout'),
            CURLOPT_USERAGENT      => (string) App::config('user_agent'),
            CURLOPT_HTTPHEADER     => [
                'Accept: ' . $accept,
                'Accept-Language: fr-FR,fr;q=0.9,en;q=0.8',
            ],
            CURLOPT_ENCODING       => '',            // gzip/deflate/br acceptés
            CURLOPT_PROTOCOLS      => CURLPROTO_HTTP | CURLPROTO_HTTPS,
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_SSL_VERIFYHOST => 2,
            CURLOPT_NOSIGNAL       => true,
            CURLOPT_HEADERFUNCTION => static function ($ch, string $line) use (&$location) {
                if (stripos($line, 'location:') === 0) {
                    $location = trim(substr($line, 9));
                }
                return strlen($line);
            },
            CURLOPT_WRITEFUNCTION  => static function ($ch, string $chunk) use (&$body, &$tooBig, $maxBytes) {
                if (strlen($body) + strlen($chunk) > $maxBytes) {
                    $tooBig = true;
                    return -1; // interrompt le transfert
                }
                $body .= $chunk;
                return strlen($chunk);
            },
        ]);
        if ($ip !== null) {
            $pin = str_contains($ip, ':') ? "[$ip]" : $ip;
            curl_setopt($ch, CURLOPT_RESOLVE, ["$host:$port:$pin"]);
        }

        $ok = curl_exec($ch);
        $status = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        $type = (string) curl_getinfo($ch, CURLINFO_CONTENT_TYPE);
        $error = curl_error($ch);
        curl_close($ch);

        if ($tooBig) {
            throw new FetchException('Réponse trop volumineuse');
        }
        if ($ok === false) {
            throw new FetchException('Erreur réseau : ' . $error);
        }
        return ['status' => $status, 'body' => $body, 'type' => strtolower($type), 'location' => $location];
    }

    /**
     * Même requête sans l'extension curl (flux PHP natifs, nécessite allow_url_fopen).
     * L'URL est réécrite vers l'IP vérifiée ; l'en-tête Host et le nom TLS restent ceux d'origine.
     */
    private static function requestStream(string $url, array $parts, ?string $ip, int $maxBytes, string $accept): array
    {
        if (!filter_var(ini_get('allow_url_fopen'), FILTER_VALIDATE_BOOL)) {
            throw new FetchException('Ni l\'extension curl ni allow_url_fopen ne sont disponibles');
        }
        $host = $parts['host'];
        $target = $url;
        if ($ip !== null) {
            $pin = str_contains($ip, ':') ? "[$ip]" : $ip;
            $target = preg_replace('#^(https?://)(?:[^@/]*@)?' . preg_quote($host, '#') . '#i', '${1}' . $pin, $url, 1) ?? $url;
        }
        $hostHeader = $host . (isset($parts['port']) ? ':' . $parts['port'] : '');
        $timeout = (int) App::config('http_timeout');
        $ctx = stream_context_create([
            'http' => [
                'method'           => 'GET',
                'header'           => "Host: $hostHeader\r\n"
                    . 'User-Agent: ' . App::config('user_agent') . "\r\n"
                    . "Accept: $accept\r\n"
                    . "Accept-Language: fr-FR,fr;q=0.9,en;q=0.8\r\n"
                    . "Accept-Encoding: identity\r\n"
                    . "Connection: close\r\n",
                'follow_location'  => 0,
                'max_redirects'    => 1,
                'timeout'          => $timeout,
                'ignore_errors'    => true,
                'protocol_version' => 1.1,
            ],
            'ssl' => [
                'peer_name'        => trim($host, '[]'),
                'verify_peer'      => true,
                'verify_peer_name' => true,
                'SNI_enabled'      => true,
            ],
        ]);

        $fp = @fopen($target, 'rb', false, $ctx);
        if ($fp === false) {
            $err = error_get_last()['message'] ?? 'connexion impossible';
            throw new FetchException('Erreur réseau : ' . preg_replace('/^.*?: /', '', $err));
        }
        stream_set_timeout($fp, $timeout);
        $deadline = microtime(true) + $timeout;
        $body = '';
        while (!feof($fp)) {
            $chunk = fread($fp, 8192);
            if ($chunk === false) {
                break;
            }
            $body .= $chunk;
            if (strlen($body) > $maxBytes) {
                fclose($fp);
                throw new FetchException('Réponse trop volumineuse');
            }
            if (microtime(true) > $deadline || (stream_get_meta_data($fp)['timed_out'] ?? false)) {
                fclose($fp);
                throw new FetchException('Délai dépassé');
            }
        }
        $headers = stream_get_meta_data($fp)['wrapper_data'] ?? [];
        fclose($fp);

        $status = 0;
        $type = '';
        $location = null;
        foreach ((array) $headers as $line) {
            if (preg_match('#^HTTP/\S+\s+(\d{3})#', $line, $m)) {
                $status = (int) $m[1];
                $type = '';
                $location = null;
            } elseif (stripos($line, 'content-type:') === 0) {
                $type = trim(substr($line, 13));
            } elseif (stripos($line, 'location:') === 0) {
                $location = trim(substr($line, 9));
            }
        }
        return ['status' => $status, 'body' => $body, 'type' => strtolower($type), 'location' => $location];
    }

    /**
     * Résout l'hôte et vérifie que TOUTES ses adresses sont publiques.
     * Retourne l'IP à épingler (null si la vérification est désactivée).
     */
    private static function resolvePublic(string $host): ?string
    {
        if (App::config('allow_private_fetch')) {
            return null;
        }
        if (filter_var($host, FILTER_VALIDATE_IP)) {
            $ips = [$host];
        } else {
            $ips = gethostbynamel($host) ?: [];
            $v6 = @dns_get_record($host, DNS_AAAA) ?: [];
            foreach ($v6 as $r) {
                if (!empty($r['ipv6'])) {
                    $ips[] = $r['ipv6'];
                }
            }
        }
        if (!$ips) {
            throw new FetchException('Hôte introuvable');
        }
        foreach ($ips as $ip) {
            if (!self::isPublicIp($ip)) {
                throw new FetchException('Adresse IP privée ou réservée refusée');
            }
        }
        // On privilégie l'IPv4, plus souvent routable depuis un LXC.
        foreach ($ips as $ip) {
            if (!str_contains($ip, ':')) {
                return $ip;
            }
        }
        return $ips[0];
    }

    public static function isPublicIp(string $ip): bool
    {
        if (!filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE)) {
            return false;
        }
        $bin = inet_pton($ip);
        if ($bin === false) {
            return false;
        }
        foreach (self::BLOCKED_CIDRS as $cidr) {
            [$net, $bits] = explode('/', $cidr);
            $netBin = inet_pton($net);
            if ($netBin === false || strlen($netBin) !== strlen($bin)) {
                continue;
            }
            $bits = (int) $bits;
            $bytes = intdiv($bits, 8);
            if (substr($bin, 0, $bytes) !== substr($netBin, 0, $bytes)) {
                continue;
            }
            $rest = $bits % 8;
            if ($rest === 0) {
                return false;
            }
            $mask = (0xFF << (8 - $rest)) & 0xFF;
            if ((ord($bin[$bytes]) & $mask) === (ord($netBin[$bytes]) & $mask)) {
                return false;
            }
        }
        return true;
    }

    /** Résout une URL relative (redirection, href) par rapport à une URL de base. */
    public static function resolveUrl(string $base, string $rel): string
    {
        $rel = trim($rel);
        if ($rel === '') {
            return $base;
        }
        if (preg_match('#^[a-z][a-z0-9+.-]*:#i', $rel)) {
            return $rel;
        }
        $b = parse_url($base);
        $scheme = $b['scheme'] ?? 'https';
        if (str_starts_with($rel, '//')) {
            return $scheme . ':' . $rel;
        }
        $authority = $scheme . '://' . ($b['host'] ?? '') . (isset($b['port']) ? ':' . $b['port'] : '');
        if (str_starts_with($rel, '/')) {
            $path = $rel;
        } elseif (str_starts_with($rel, '?') || str_starts_with($rel, '#')) {
            return $authority . ($b['path'] ?? '/') . $rel;
        } else {
            $dir = preg_replace('#/[^/]*$#', '/', $b['path'] ?? '/');
            $path = ($dir ?: '/') . $rel;
        }
        // Normalise les segments "." et ".."
        [$p, $q] = array_pad(explode('?', $path, 2), 2, null);
        $out = [];
        foreach (explode('/', $p) as $seg) {
            if ($seg === '..') {
                array_pop($out);
            } elseif ($seg !== '.') {
                $out[] = $seg;
            }
        }
        $p = implode('/', $out);
        if (!str_starts_with($p, '/')) {
            $p = '/' . $p;
        }
        return $authority . $p . ($q !== null ? '?' . $q : '');
    }
}

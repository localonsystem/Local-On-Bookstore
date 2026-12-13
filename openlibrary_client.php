<?php
// Open Library API client (search, works, covers). No API key needed.
// Responses are cached on disk for 24 h; the stale cache is served if the service is down.
require_once __DIR__ . '/config.php';

if (!defined('OL_CACHE_TTL')) { define('OL_CACHE_TTL', 86400); define('OL_TIMEOUT', 6); define('OL_FIELDS', 'key,title,author_name,first_publish_year,cover_i,subject,number_of_pages_median'); }

if (!function_exists('ol_http_get')) {

    function ol_http_get(string $url): array {
        $ua = 'MoodOut/1.0 (IT307 school project' . (OPENLIBRARY_CONTACT !== '' ? '; ' . OPENLIBRARY_CONTACT : '') . ')';

        if (function_exists('curl_init')) {
            $ch = curl_init($url);
            $opts = [
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_CONNECTTIMEOUT => 4,
                CURLOPT_TIMEOUT        => OL_TIMEOUT,
                CURLOPT_FOLLOWLOCATION => true,
                CURLOPT_MAXREDIRS      => 3,
                CURLOPT_USERAGENT      => $ua,
                CURLOPT_HTTPHEADER     => ['Accept: application/json'],
                CURLOPT_PROTOCOLS      => CURLPROTO_HTTP | CURLPROTO_HTTPS,
                CURLOPT_REDIR_PROTOCOLS=> CURLPROTO_HTTP | CURLPROTO_HTTPS,
                CURLOPT_MAXFILESIZE    => 2 * 1024 * 1024,
            ];
            // Some Windows/XAMPP setups have no CA bundle configured. Use a known one if present.
            // (Certificate checking is NEVER switched off.)
            if (!ini_get('curl.cainfo') && !ini_get('openssl.cafile')) {
                foreach (['C:\\xampp\\apache\\bin\\curl-ca-bundle.crt', 'C:\\xampp\\php\\extras\\ssl\\cacert.pem',
                          'C:\\wamp64\\bin\\php\\cacert.pem', '/etc/ssl/certs/ca-certificates.crt'] as $ca) {
                    if (@is_file($ca)) { $opts[CURLOPT_CAINFO] = $ca; break; }
                }
            }
            curl_setopt_array($ch, $opts);
            $body = curl_exec($ch);
            $code = (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
            $err  = curl_error($ch);
            curl_close($ch);
            if ($body === false) return [false, $err !== '' ? $err : 'request failed', $code];
            if ($code < 200 || $code >= 300) return [false, 'HTTP ' . $code, $code];
            return [true, (string)$body, $code];
        }

        $ctx = stream_context_create(['http' => [
            'method' => 'GET', 'timeout' => OL_TIMEOUT, 'ignore_errors' => true,
            'header' => "Accept: application/json\r\nUser-Agent: $ua\r\n",
        ]]);
        $body = @file_get_contents($url, false, $ctx);
        $code = 0;
        if (isset($http_response_header[0]) && preg_match('~\s(\d{3})\s~', $http_response_header[0], $m)) $code = (int)$m[1];
        if ($body === false) return [false, 'request failed', $code];
        if ($code < 200 || $code >= 300) return [false, 'HTTP ' . $code, $code];
        return [true, $body, $code];
    }

    function ol_cache_dir(): string {
        $d = __DIR__ . '/cache/openlibrary';
        if (!is_dir($d)) @mkdir($d, 0755, true);
        return $d;
    }

    function ol_get_json(string $path_and_query): array {
        $url   = OPENLIBRARY_BASE . $path_and_query;
        $file  = ol_cache_dir() . '/' . sha1($url) . '.json';
        $cache = null;
        if (is_file($file)) { $c = json_decode((string)@file_get_contents($file), true); if (is_array($c) && isset($c['t'], $c['data'])) $cache = $c; }

        if ($cache && (time() - (int)$cache['t']) < OL_CACHE_TTL) {
            return ['ok' => true, 'data' => $cache['data'], 'cached' => true, 'stale' => false, 'error' => null];
        }
        [$ok, $body, ] = ol_http_get($url);
        if ($ok) {
            $data = json_decode($body, true);
            if (is_array($data)) {
                @file_put_contents($file, json_encode(['t' => time(), 'data' => $data]), LOCK_EX);
                return ['ok' => true, 'data' => $data, 'cached' => false, 'stale' => false, 'error' => null];
            }
            $ok = false; $body = 'invalid response from Open Library';
        }
        if ($cache) return ['ok' => true, 'data' => $cache['data'], 'cached' => true, 'stale' => true, 'error' => null];
        return ['ok' => false, 'data' => null, 'cached' => false, 'stale' => false, 'error' => (string)$body];
    }

    function ol_clean_str($v, int $max = 255): string {
        if (!is_string($v)) return '';
        $v = trim(preg_replace('/\s+/u', ' ', $v));
        return mb_substr($v, 0, $max);
    }

    function ol_normalize_doc($d): ?array {
        if (!is_array($d)) return null;
        $title = ol_clean_str($d['title'] ?? '');
        if ($title === '') return null;
        $author = (isset($d['author_name']) && is_array($d['author_name'])) ? ol_clean_str($d['author_name'][0] ?? '') : '';
        $year   = isset($d['first_publish_year']) && is_numeric($d['first_publish_year']) ? (int)$d['first_publish_year'] : null;
        $cover  = (isset($d['cover_i']) && is_numeric($d['cover_i']) && (int)$d['cover_i'] > 0)
                    ? OPENLIBRARY_COVERS . '/b/id/' . (int)$d['cover_i'] . '-M.jpg' : null;
        $subjects = [];
        if (isset($d['subject']) && is_array($d['subject'])) {
            foreach ($d['subject'] as $s) { $s = ol_clean_str($s, 60); if ($s !== '') $subjects[] = $s; if (count($subjects) >= 8) break; }
        }
        $work = null;
        if (isset($d['key']) && is_string($d['key']) && preg_match('~(OL\d+W)$~', $d['key'], $m)) $work = $m[1];
        return [
            'title' => $title, 'author' => $author, 'year' => $year, 'cover_url' => $cover,
            'subjects' => $subjects, 'work' => $work,
            'pages' => isset($d['number_of_pages_median']) && is_numeric($d['number_of_pages_median']) ? (int)$d['number_of_pages_median'] : null,
        ];
    }

    function ol_search(string $q, int $limit = 6): array {
        $r = ol_get_json('/search.json?' . http_build_query(['q' => $q, 'fields' => OL_FIELDS, 'limit' => $limit]));
        return ol_wrap_search($r);
    }

    function ol_search_title(string $title, string $author = '', int $limit = 3): array {
        $params = ['title' => $title, 'fields' => OL_FIELDS, 'limit' => $limit];
        if ($author !== '') $params['author'] = $author;
        return ol_wrap_search(ol_get_json('/search.json?' . http_build_query($params)));
    }

    function ol_wrap_search(array $r): array {
        $out = ['ok' => $r['ok'], 'results' => [], 'cached' => $r['cached'], 'stale' => $r['stale'], 'error' => $r['error']];
        if (!$r['ok']) return $out;
        if (!isset($r['data']['docs']) || !is_array($r['data']['docs'])) { $out['ok'] = false; $out['error'] = 'unexpected response format'; return $out; }
        foreach ($r['data']['docs'] as $d) { $n = ol_normalize_doc($d); if ($n) $out['results'][] = $n; }
        return $out;
    }

    function ol_work_description(string $work): string {
        if (!preg_match('~^OL\d+W$~', $work)) return '';
        $r = ol_get_json('/works/' . $work . '.json');
        if (!$r['ok']) return '';
        $d = $r['data']['description'] ?? '';
        if (is_array($d)) $d = $d['value'] ?? '';
        if (!is_string($d)) return '';
        $d = preg_split('~\r?\n-{5,}~', $d)[0];
        $d = preg_replace('~\[([^\]]+)\]\([^)]*\)~', '$1', $d);
        $d = trim(preg_replace("~[ \t]+~", ' ', strip_tags($d)));
        return mb_substr($d, 0, 1200);
    }

    function ol_best_match(array $results, string $title): ?array {
        $norm = function ($s) { return preg_replace('~[^a-z0-9]+~', ' ', mb_strtolower($s)); };
        $t = trim($norm($title));
        foreach ($results as $r) { if (trim($norm($r['title'])) === $t) return $r; }
        foreach ($results as $r) { $x = trim($norm($r['title'])); if ($t !== '' && (strpos($x, $t) === 0 || strpos($t, $x) === 0)) return $r; }
        return null;
    }
}

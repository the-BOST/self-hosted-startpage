<?php
declare(strict_types=1);

namespace StartMe;

/**
 * Lecture des flux RSS 2.0 / RSS 1.0 (RDF) / Atom, avec cache de 30 minutes (data/cache).
 * En cas d'échec, l'ancienne version du cache est servie.
 */
final class Rss
{
    private const MAX_ITEMS = 30;

    /** @return array{title:string, items:array, fetched_at:int, error:?string} */
    public function get(string $url, bool $force = false): array
    {
        $cache = new Store(App::path('cache/rss-' . sha1($url) . '.php'));
        $row = $cache->exists() ? $cache->read() : null;
        $fresh = $row && time() - (int) $row['fetched_at'] < (int) App::config('rss_ttl');

        if ($fresh && !$force) {
            return self::result($row);
        }
        try {
            $res = Http::get($url, (int) App::config('rss_max_bytes'), 'application/rss+xml, application/atom+xml, application/xml;q=0.9, text/xml;q=0.8, */*;q=0.5');
            [$title, $items] = self::parse($res['body']);
            $row = ['url' => $url, 'title' => $title, 'items' => $items, 'fetched_at' => time(), 'error' => null];
        } catch (FetchException $e) {
            if (!$row) {
                return ['title' => '', 'items' => [], 'fetched_at' => 0, 'error' => $e->getMessage()];
            }
            // On garde l'ancienne version et on retentera dans 5 minutes au lieu de 30
            $row['error'] = $e->getMessage();
            $row['fetched_at'] = time() - (int) App::config('rss_ttl') + 300;
        }
        $cache->write(static function (array &$d) use ($row) {
            $d = $row;
        });
        return self::result($row);
    }

    private static function result(array $row): array
    {
        return [
            'title'      => (string) ($row['title'] ?? ''),
            'items'      => is_array($row['items'] ?? null) ? $row['items'] : [],
            'fetched_at' => (int) ($row['fetched_at'] ?? 0),
            'error'      => $row['error'] ?? null,
        ];
    }

    /** @return array{0:string, 1:array} [titre du flux, articles] */
    public static function parse(string $xml): array
    {
        if (!function_exists('simplexml_load_string')) {
            return self::parseWithoutXml($xml);
        }
        $prev = libxml_use_internal_errors(true);
        // LIBXML_NONET : aucune ressource externe ; les entités externes sont désactivées par défaut en PHP 8.
        $doc = simplexml_load_string(trim($xml), \SimpleXMLElement::class, LIBXML_NONET | LIBXML_NOCDATA | LIBXML_COMPACT);
        libxml_clear_errors();
        libxml_use_internal_errors($prev);
        if ($doc === false) {
            throw new FetchException('Flux illisible (XML invalide)');
        }

        $items = [];
        $root = strtolower($doc->getName());
        if ($root === 'feed') {
            // Atom
            $title = (string) $doc->title;
            foreach ($doc->entry as $e) {
                $link = '';
                foreach ($e->link as $l) {
                    $rel = (string) ($l['rel'] ?? 'alternate');
                    if ($rel === 'alternate' || $link === '') {
                        $link = (string) $l['href'];
                    }
                }
                $items[] = self::item((string) $e->title, $link, (string) ($e->published ?: $e->updated));
            }
        } elseif ($root === 'rss') {
            $title = (string) $doc->channel->title;
            foreach ($doc->channel->item as $i) {
                $dc = $i->children('http://purl.org/dc/elements/1.1/');
                $items[] = self::item((string) $i->title, (string) ($i->link ?: $i->guid), (string) ($i->pubDate ?: $dc->date));
            }
        } elseif ($root === 'rdf') {
            // RSS 1.0 : les éléments sont dans l'espace de noms par défaut RSS 1.0
            $ns = $doc->children('http://purl.org/rss/1.0/');
            $title = (string) $ns->channel->title;
            foreach ($ns->item as $i) {
                $dc = $i->children('http://purl.org/dc/elements/1.1/');
                $items[] = self::item((string) $i->title, (string) $i->link, (string) $dc->date);
            }
        } else {
            throw new FetchException('Format de flux non reconnu');
        }

        $items = array_values(array_filter($items));
        return [Util::str($title, 200), array_slice($items, 0, self::MAX_ITEMS)];
    }

    /** Analyse de secours (extension SimpleXML absente) : RSS 2.0, RSS 1.0 et Atom. */
    private static function parseWithoutXml(string $xml): array
    {
        $text = static function (string $block, string $tag): string {
            if (!preg_match('/<' . $tag . '\b[^>]*>(.*?)<\/' . $tag . '>/is', $block, $m)) {
                return '';
            }
            $v = preg_replace('/^\s*<!\[CDATA\[(.*)\]\]>\s*$/s', '$1', $m[1]) ?? $m[1];
            return trim(html_entity_decode($v, ENT_QUOTES | ENT_XML1, 'UTF-8'));
        };
        $xml = Util::toUtf8($xml);
        $items = [];
        if (preg_match('/<feed\b/i', $xml)) {
            preg_match_all('/<entry\b.*?<\/entry>/is', $xml, $blocks);
            foreach ($blocks[0] as $e) {
                $link = '';
                if (preg_match_all('/<link\b[^>]*>/i', $e, $links)) {
                    foreach ($links[0] as $l) {
                        $rel = preg_match('/\brel\s*=\s*["\']([^"\']*)/i', $l, $r) ? $r[1] : 'alternate';
                        if (preg_match('/\bhref\s*=\s*["\']([^"\']*)/i', $l, $h) && ($rel === 'alternate' || $link === '')) {
                            $link = html_entity_decode($h[1], ENT_QUOTES | ENT_XML1, 'UTF-8');
                        }
                    }
                }
                $items[] = self::item($text($e, 'title'), $link, $text($e, 'published') ?: $text($e, 'updated'));
            }
            $head = preg_replace('/<entry\b.*$/is', '', $xml) ?? '';
        } elseif (preg_match('/<(rss|rdf:RDF)\b/i', $xml)) {
            preg_match_all('/<item\b.*?<\/item>/is', $xml, $blocks);
            foreach ($blocks[0] as $i) {
                $items[] = self::item($text($i, 'title'), $text($i, 'link') ?: $text($i, 'guid'), $text($i, 'pubDate') ?: $text($i, 'dc:date'));
            }
            $head = preg_replace('/<item\b.*$/is', '', $xml) ?? '';
        } else {
            throw new FetchException('Format de flux non reconnu');
        }
        $items = array_values(array_filter($items));
        return [Util::str($text($head, 'title'), 200), array_slice($items, 0, self::MAX_ITEMS)];
    }

    private static function item(string $title, string $link, string $date): ?array
    {
        $link = Util::normalizeUrl(trim($link));
        if ($link === null) {
            return null;
        }
        $title = html_entity_decode(strip_tags($title), ENT_QUOTES | ENT_HTML5, 'UTF-8');
        $ts = $date !== '' ? strtotime($date) : false;
        return [
            'title' => Util::str(preg_replace('/\s+/u', ' ', $title), 300) ?: $link,
            'url'   => $link,
            'date'  => $ts ?: null,
        ];
    }
}

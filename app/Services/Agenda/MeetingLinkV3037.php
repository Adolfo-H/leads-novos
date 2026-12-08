<?php

namespace App\Services\Agenda;

use Illuminate\Support\Facades\Schema;

/** Extract only direct, known meeting links. Never fetch them. */
final class MeetingLinkV3037
{
    public static function schemaReady(): bool
    {
        // During an incremental installation the old schema remains usable.
        return Schema::hasColumn('ec_agenda_events', 'join_url_encrypted')
            && Schema::hasColumn('ec_agenda_calendars', 'share_meeting_links');
    }

    public static function accepts(string $url): bool
    {
        if (strlen($url) > 4096 || ! str_starts_with($url, 'https://')
            || preg_match('/[\x00-\x20\x7f<>"\'\\\\]/', $url) === 1
            || preg_match('/%(?![0-9a-f]{2})|%(?:0[0-9a-f]|1[0-9a-f]|7f)/i', $url) === 1) {
            return false;
        }
        $parts = parse_url($url);
        if (! is_array($parts) || ($parts['scheme'] ?? '') !== 'https' || ! isset($parts['host'], $parts['path'])
            || isset($parts['user']) || isset($parts['pass']) || isset($parts['port']) || isset($parts['fragment'])) {
            return false;
        }
        $host = strtolower($parts['host']);
        $path = $parts['path'];
        if ($host === 'meet.google.com') {
            return preg_match('~^/[a-z]{3}-[a-z]{4}-[a-z]{3}/?$~D', $path) === 1;
        }
        if (! in_array($host, ['teams.microsoft.com', 'teams.live.com', 'teams.cloud.microsoft'], true)) {
            return false;
        }
        // Match only joining paths, not general Teams navigation or redirects.
        if (preg_match('~^/(?:meet/[0-9]+|l/meetup-join/[A-Za-z0-9._%:@\~-]+/[0-9]+|v2/meet/[0-9]+)/?$~D', $path) !== 1) {
            return false;
        }
        foreach (explode('/', substr(rtrim($path, '/'), 1)) as $segment) {
            $decoded = rawurldecode($segment);
            if ($decoded === '' || $decoded === '.' || $decoded === '..' || preg_match('/[\x00-\x20\x7f\/%\\\\]/', $decoded) === 1) {
                return false;
            }
        }

        return true;
    }

    /** @param list<string> $fields Ordered from explicit conferencing properties to descriptive text. */
    public static function extract(array $fields): ?string
    {
        foreach ($fields as $field) {
            // HTML descriptions sometimes encode query delimiters as &amp;.
            $text = html_entity_decode($field, ENT_QUOTES | ENT_HTML5, 'UTF-8');
            preg_match_all('~https://[^\s<>"\'\\\\\[\]]+~i', $text, $matches);
            $links = [];
            foreach ($matches[0] as $match) {
                $url = rtrim($match, '.,);');
                if (self::accepts($url)) {
                    $links[$url] = true;
                }
            }
            if (count($links) === 1) {
                return (string) array_key_first($links);
            }
            if (count($links) > 1) {
                // Do not guess which meeting to join if this source is ambiguous.
                return null;
            }
        }

        return null;
    }

    public static function redactTitle(string $title): string
    {
        // Do not reveal URLs through SUMMARY when meeting-link sharing is off.
        return trim((string) preg_replace('~https?://[^\s<>"\']+~iu', '[link]', $title)) ?: 'Compromisso';
    }
}

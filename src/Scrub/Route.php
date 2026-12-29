<?php

declare(strict_types=1);

namespace Mothtrap\Scrub;

/**
 * The parameters of a route. The transaction of an event is often the template
 * of the route, for example "POST /password/reset/{token}". So it tells the name
 * of each part of the path.
 *
 * @internal
 */
final class Route
{
    public const SECRET = 1;

    /** The name tells that a long random value is not a token. */
    public const USUAL = 2;

    /**
     * The names of a value that is random but opens nothing: the hash of a file,
     * or the name of a page.
     */
    private const USUAL_NAMES = [
        'hash', 'sha', 'sha1', 'sha256', 'md5', 'checksum', 'digest', 'etag', 'commit', 'revision', 'slug', 'filename',
    ];

    /**
     * SECRET or USUAL for a part of the path, as explode('/') gives the parts.
     * It is empty when the transaction is not a template of the path. The app can
     * be in a folder of the host, so the template is the end of the path.
     *
     * @return array<int, int>
     */
    public static function parts(string $transaction, string $path, Rules $rules): array
    {
        // A method can be before the template, for example "GET /a".
        if (preg_match('~^[A-Z]*\s*(/.*[{:<].*)$~sD', $transaction, $match) !== 1) {
            return [];
        }
        $template = explode('/', trim($match[1], '/'));
        $values = explode('/', rtrim($path, '/'));
        $offset = count($values) - count($template);
        if ($offset < 0) {
            return [];
        }
        $parts = [];
        $before = '';
        foreach ($template as $index => $name) {
            $value = $values[$offset + $index];
            $parameter = self::parameter($name);
            if ($parameter !== null) {
                if ($rules->hasProjectWord($parameter) || Facts::isSecretPart($parameter, $before, $value, $rules->rule($parameter, $before))) {
                    $parts[$offset + $index] = self::SECRET;
                } elseif (in_array(Keys::exact($parameter), self::USUAL_NAMES, true)) {
                    $parts[$offset + $index] = self::USUAL;
                }
            } elseif ($name === $value) {
                $before = $name;
            } else {
                return [];
            }
        }

        return $parts;
    }

    /**
     * The name of a parameter: {token}, {token?} and {post:slug} of Laravel,
     * {path:path} of FastAPI, :token of Express, and <token> and <int:id> of
     * Django and Flask.
     */
    private static function parameter(string $part): ?string
    {
        return match (true) {
            str_starts_with($part, '{') && str_ends_with($part, '}') => substr($part, 1, strcspn($part, ':?}', 1)),
            str_starts_with($part, '<') && str_ends_with($part, '>') => (string) preg_replace('~^.*:~s', '', substr($part, 1, -1)),
            str_starts_with($part, ':') => substr($part, 1, strcspn($part, '?(', 1)),
            default => null,
        };
    }
}

<?php

declare(strict_types=1);

namespace Mothtrap;

use Throwable;

/**
 * Makes the user of an event. The app chose each field that comes here, or an
 * option added it (see FoundUser). So each field goes out, except a credential.
 *
 * @internal
 */
final class UserFields
{
    /** The fields that the protocol knows, with their largest number of characters. */
    private const FIELDS = ['id' => 128, 'email' => 256, 'username' => 128, 'name' => 256, 'ip_address' => 45];

    public function __construct(private readonly Scrubber $scrubber) {}

    /**
     * The user of an object, for example of an Eloquent model. The app did not
     * choose each field of the object, so the result has only the id.
     *
     * @return array{id?: int|string}
     */
    public static function ofObject(object $user): array
    {
        $id = null;
        try {
            $id = match (true) {
                method_exists($user, 'getAuthIdentifier') => $user->getAuthIdentifier(),
                Serializer::isModel($user) => ModelAttributes::key($user),
                default => get_object_vars($user)['id'] ?? null,
            };
        } catch (Throwable) {
            // A strict model throws when its query did not load the id.
        }
        $id = is_object($id) ? Serializer::value($id, 1) : $id;

        return is_int($id) || is_string($id) ? ['id' => $id] : [];
    }

    /**
     * A field that the protocol does not know goes to user.data.
     *
     * @param  array<mixed>  $user
     * @return array{array<string, mixed>, list<string>} The user, and the fields that this method moved to user.data.
     */
    public function read(array $user): array
    {
        $own = is_array($user['data'] ?? null) ? $user['data'] : null;
        if ($own !== null) {
            unset($user['data']);
        }
        // infer_ip is a field of the protocol for browsers.
        unset($user['infer_ip']);
        $out = [];
        foreach (self::FIELDS as $name => $max) {
            $text = self::text($user[$name] ?? null);
            if ($text !== null) {
                $text = Serializer::cut($text, $max, $this->scrubber);
                $out[$name] = $name === 'id' ? $this->scrubber->scrubId($text) : $this->scrubber->scrubText($text);
                unset($user[$name]);
            }
        }
        $moved = array_diff_key(array_filter($user, static fn(mixed $value): bool => $value !== null), $own ?? []);
        // The limit for the number of fields keeps the first fields.
        $data = ($own ?? []) + $moved;
        if ($data !== []) {
            $data = Serializer::value(ModelKeys::in($data), 3, $this->scrubber);
            $out['data'] = $this->scrubber->scrubDeep($data);
        }

        return [$out, array_map(strval(...), array_keys($moved))];
    }

    /**
     * The text of a value. Null for an array, for a boolean, and for an object
     * that is not a text, for example a model.
     */
    private static function text(mixed $value): ?string
    {
        if (is_object($value)) {
            $value = Serializer::value($value, 1);
        }

        return is_string($value) || is_int($value) || is_float($value) ? (string) $value : null;
    }
}

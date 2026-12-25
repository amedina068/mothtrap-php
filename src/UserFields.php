<?php

declare(strict_types=1);

namespace Mothtrap;

use BackedEnum;
use DateTimeInterface;
use Stringable;
use Throwable;
use Traversable;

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

    /**
     * @param  bool  $hidesIpAddress  See Options::hidesIpAddress().
     */
    public function __construct(
        private readonly Scrubber $scrubber,
        private readonly bool $hidesIpAddress = false,
    ) {}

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
        $id = is_int($id) ? $id : self::text($id);

        return $id === null ? [] : ['id' => $id];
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
        if ($this->hidesIpAddress) {
            unset($user['ip_address']);
        }
        $out = [];
        foreach (self::FIELDS as $name => $max) {
            $value = $user[$name] ?? null;
            $text = self::text($value);
            if (is_object($value)) {
                unset($user[$name]);
            }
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
     * The text of a value. An object of the app can be a value, for example an
     * id. Null for an array, for a boolean, and for an object with no text of
     * its own. The text of a model or of a collection has all its data, so it
     * is null too.
     */
    public static function text(mixed $value): ?string
    {
        try {
            return match (true) {
                is_string($value), is_int($value), is_float($value) => (string) $value,
                $value instanceof BackedEnum => (string) $value->value,
                $value instanceof DateTimeInterface => $value->format(DateTimeInterface::RFC3339),
                $value instanceof Stringable => self::textOfObject($value),
                default => null,
            };
        } catch (Throwable) {
            return null;
        }
    }

    /**
     * The interfaces of an object do not tell if it is one value. A UUID and an
     * amount can have jsonSerialize() and toArray(), the same as a collection.
     * But the text of an object that holds data is JSON.
     */
    private static function textOfObject(Stringable $value): ?string
    {
        if ($value instanceof Traversable || $value instanceof Throwable || Serializer::isModel($value)) {
            return null;
        }
        $text = (string) $value;
        $isJson = in_array(ltrim($text)[0] ?? '', ['{', '['], true) && is_array(json_decode($text, true));

        return $isJson ? null : $text;
    }
}

<?php

declare(strict_types=1);

namespace Mothtrap;

/**
 * Decides which fields of a user can go to user.data. The app gives these
 * fields with setUser(), and the protocol has no place for them.
 *
 * @internal
 */
final class UserFields
{
    /** The names of a person. A nested "name" is often the name of a plan or of a team, so NAME is only for the first level. */
    private const NAME = '~^(?:user_?)?names?$~';

    private const PERSON_NAME = '~(?:^|_)(?:(?:first|last|middle|full|given|family|display|maiden|legal|preferred|real|screen|nick|user|sur|fore)_?names?|nombres?|apellidos?)(?:_|$)~';

    private const EMAIL = '~^e?_?mail(?:_?address)?$~';

    /** "zip" does not match, because the name is split into its words first. */
    private const IP = '~(?:^|_)(?:ips?\d*|ip_?v[46]|ip_?addr(?:ess(?:es)?)?|remote_?addr(?:ess)?)(?:_|$)~';

    /**
     * A phone number, an address and a birth date. No option is for them, so
     * scrub_allow keeps them. "phone_verified" and "address_id" do not match.
     */
    private const PRIVATE = '~(?:^|_)(?:(?:tele|cell)?phones?|mobiles?|address(?:es)?|streets?|birth_?days?|birth_?dates?|date_of_birth|dob)\d*(?:_|$)'
        . '(?!(?:.*_)?(?:id|ids|count|type|status|verified|confirmed|verified_at|confirmed_at|app|os|version)$)~';

    /** The process writes this many lines or fewer for one event. */
    private const MAX_LINES = 20;

    /** @var array<string, string> Each field that does not go out as it is, with the option that keeps it. */
    private array $removed = [];

    public function __construct(private readonly Options $options, private readonly Scrubber $scrubber) {}

    /**
     * Filters the fields that the SDK moves to user.data.
     *
     * @param  array<mixed>  $fields
     * @return array<mixed>
     */
    public function filterMoved(array $fields): array
    {
        // An object, for example a model, becomes an array here. So the rules
        // also read its names.
        $fields = Serializer::value(array_filter($fields, static fn(mixed $value): bool => $value !== null), 3);

        return is_array($fields) ? $this->filter($fields, true) : [];
    }

    /**
     * Filters the user.data that the app wrote itself. Only the names of the
     * protocol obey their options here.
     *
     * @param  array<mixed>  $data
     * @return array<mixed>
     */
    public function filterOwn(array $data): array
    {
        foreach ($data as $name => $value) {
            $option = match (str_replace(['_', '-'], '', strtolower((string) $name))) {
                'email' => $this->options->sendUserEmail ? null : 'send_user_email',
                'name', 'username' => $this->options->sendUserName ? null : 'send_user_name',
                'ip', 'ipaddress' => $this->options->sendUserIp ? null : 'send_user_ip',
                default => null,
            };
            if ($option !== null) {
                unset($data[$name]);
                $this->tell((string) $name, $value, $option);
            }
        }

        return $data;
    }

    /**
     * @return list<string> One text for each field that does not go out as it is.
     */
    public function explain(): array
    {
        $lines = [];
        foreach (array_slice($this->removed, 0, self::MAX_LINES, true) as $name => $option) {
            $name = $this->scrubber->scrubText(Serializer::cut((string) $name, 64));
            $lines[] = $option === 'scrub_allow'
                ? "The SDK filtered the field {$name} of the user. The option scrub_allow keeps it."
                : "The SDK removed the field {$name} of the user. The option {$option} keeps it.";
        }

        return $lines;
    }

    /**
     * @param  array<mixed>  $fields
     * @return array<mixed>
     */
    private function filter(array $fields, bool $isFirstLevel): array
    {
        foreach ($fields as $name => $value) {
            $option = is_string($name) ? $this->optionFor($name, $isFirstLevel) : null;
            if ($option === 'scrub_allow') {
                $fields[$name] = Scrubber::FILTERED;
            } elseif ($option !== null) {
                unset($fields[$name]);
            } elseif (is_array($value)) {
                $fields[$name] = $this->filter($value, false);
            }
            if ($option !== null) {
                $this->tell((string) $name, $value, $option);
            }
        }

        return $fields;
    }

    /**
     * The option that must change before the field can go out, or null.
     */
    private function optionFor(string $name, bool $isFirstLevel): ?string
    {
        // PHP 8 code often writes "IPv4", and splitKey() sees the words "I" and "Pv4".
        $words = trim((string) preg_replace('/[^a-z0-9]+/', '_', Scrubber::splitKey(str_replace('IPv', 'Ipv', $name))), '_');

        return match (true) {
            preg_match(self::EMAIL, $words) === 1 => $this->options->sendUserEmail ? null : 'send_user_email',
            preg_match(self::IP, $words) === 1 => $this->options->sendUserIp ? null : 'send_user_ip',
            ($isFirstLevel && preg_match(self::NAME, $words) === 1) || preg_match(self::PERSON_NAME, $words) === 1 => $this->options->sendUserName ? null : 'send_user_name',
            preg_match(self::PRIVATE, $words) === 1 => $this->scrubber->allows($name) ? null : 'scrub_allow',
            default => null,
        };
    }

    private function tell(string $name, mixed $value, string $option): void
    {
        if ($value !== null) {
            $this->removed[$name] = $option;
        }
    }
}

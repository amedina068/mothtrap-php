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
    /** The names of a person. A "name" under one of NAMED_PARENTS is not the name of a person. */
    private const NAME = '~^(?:user_?)?names?_?\d*$~';

    /** The last word of a key, for example of "current_team". */
    private const NAMED_PARENTS = '~(?:^|_)(?:teams?|plans?|company|companies|organi[sz]ations?|tenants?|roles?|groups?|projects?|stores?|shops?)$~';

    private const PERSON_NAME = '~(?:^|_)(?:(?:first|last|middle|full|given|family|display|maiden|legal|preferred|real|screen|nick|user|sur|fore|f|l)_?names?|names?_?(?:first|last|middle|full|given|family)'
        . '|(?:(?:primer|segundo)_?)?nombres?(?:_?completos?)?|apellidos?(?:_?(?:paterno|materno))?)\d*(?:_|$)' . self::NOT_A_FACT . '~';

    private const EMAIL = '~(?:^|_)(?:(?:work|user|home|personal|contact|billing)_?)?(?:e_?)?(?:mails?|mail_?address(?:es)?|correos?)\d*(?:_|$)' . self::NOT_A_FACT . '~';

    /** "zip" does not match, because the name is split into its words first. */
    private const IP = '~(?:^|_)(?:(?:(?:login|sign_?in|client|user|remote)_?)?ips?\d*|ip_?v[46]|ip_?addr(?:ess(?:es)?)?|remote_?addr(?:ess)?)(?:_|$)~';

    /**
     * A phone number, an address and a birth date. No option is for them, so
     * scrub_allow keeps them.
     */
    private const PRIVATE = '~(?:^|_)(?:(?:(?:tele|cell|mobile|home|work|contact)_?)?phones?(?:_?numbers?)?|mobiles?(?:_?numbers?)?|whatsapps?|(?:(?:home|work|street|billing|shipping|postal|mailing)_?)?address(?:es)?|streets?|birth_?days?|birth_?dates?|date_?of_?birth|dob'
        . '|(?:numero_?(?:de_?)?)?(?:telefonos?|celular(?:es)?|movil(?:es)?)|direccion(?:es)?|domicilios?|calles?|fecha_?(?:de_?)?nacimiento|cumpleanos)\d*(?:_|$)' . self::NOT_A_FACT . '~';

    /** "phone_verified", "email_count" and "address_id" do not have the phone number, the email or the address. */
    private const NOT_A_FACT = '(?!(?:.*_)?(?:id|ids|count|type|status|verified|confirmed|verified_at|confirmed_at|enabled|notifications|frequency|app|os|version)$)';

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
        $fields = Serializer::value(array_filter($fields, static fn(mixed $value): bool => $value !== null), 3, $this->scrubber);
        $fields = is_array($fields) ? $this->filter($fields, '') : [];
        // The version before did not send these fields. So the app did not
        // choose to send their secrets when it turned the scrubber off.
        $scrubbed = $this->options->scrub ? $fields : $this->scrubber->scrubDeep($fields);

        return is_array($scrubbed) ? $scrubbed : [];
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
            $name = Serializer::cut($this->scrubber->scrubText(Serializer::cut((string) $name, 200, $this->scrubber)), 64);
            $lines[] = $option === 'scrub_allow'
                ? "The SDK filtered the field {$name} of the user. The option scrub_allow keeps it."
                : "The SDK removed the field {$name} of the user. The option {$option} keeps it.";
        }

        return $lines;
    }

    /**
     * @param  array<mixed>  $fields
     * @param  string  $parent  The key that has these fields. A list gives its own key to its items.
     * @return array<mixed>
     */
    private function filter(array $fields, string $parent): array
    {
        foreach ($fields as $name => $value) {
            $option = is_string($name) ? $this->optionFor($name, $parent) : null;
            if ($option === 'scrub_allow') {
                $fields[$name] = Scrubber::FILTERED;
            } elseif ($option !== null) {
                unset($fields[$name]);
            } elseif (is_array($value)) {
                $fields[$name] = $this->filter($value, is_string($name) ? $name : $parent);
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
    private function optionFor(string $name, string $parent): ?string
    {
        $plain = strtr($name, ['á' => 'a', 'é' => 'e', 'í' => 'i', 'ó' => 'o', 'ú' => 'u', 'ñ' => 'n', 'Á' => 'A', 'É' => 'E', 'Í' => 'I', 'Ó' => 'O', 'Ú' => 'U', 'Ñ' => 'N']);
        // The first form has "IPs" and "IPv4" as one word, and the second form splits "IPAddress".
        $forms = [Scrubber::splitKey($plain, false), Scrubber::splitKey($plain)];

        return match (true) {
            self::has(self::EMAIL, $forms) => $this->options->sendUserEmail ? null : 'send_user_email',
            self::has(self::IP, $forms) => $this->options->sendUserIp ? null : 'send_user_ip',
            (self::has(self::NAME, $forms) && ! self::has(self::NAMED_PARENTS, [Scrubber::splitKey($parent)])) || self::has(self::PERSON_NAME, $forms) => $this->options->sendUserName ? null : 'send_user_name',
            self::has(self::PRIVATE, $forms) => $this->scrubber->allows($name) ? null : 'scrub_allow',
            default => null,
        };
    }

    /**
     * @param  list<string>  $forms
     */
    private static function has(string $pattern, array $forms): bool
    {
        foreach ($forms as $form) {
            if (preg_match($pattern, trim((string) preg_replace('/[^a-z0-9]+/', '_', $form), '_')) === 1) {
                return true;
            }
        }

        return false;
    }

    private function tell(string $name, mixed $value, string $option): void
    {
        if ($value !== null) {
            $this->removed[$name] = $option;
        }
    }
}

<?php

declare(strict_types=1);

namespace Mothtrap;

/**
 * The user that the SDK itself found, for example the user of the auth of a
 * framework, or the IP address of the request. The app did not choose these
 * fields, so only the id and the IP address go out, and send_user_ip turns the
 * address off. Each other option adds its field.
 *
 * A user in an event with no FoundUser comes from the app, and all its fields
 * go out. So an integration must use this class for each user that it finds.
 *
 * @internal Only the packages of Mothtrap use it.
 */
final class FoundUser
{
    public function __construct(
        public readonly int|string|null $id = null,
        public readonly ?string $email = null,
        public readonly ?string $username = null,
        public readonly ?string $name = null,
        public readonly ?string $ipAddress = null,
    ) {}

    /**
     * Adds the fields that the options allow. The fields of the app win. A
     * user of the app with an id gets only the IP address, because the found
     * user can be another person.
     *
     * If the event has the user null, the app removed the user, and the event
     * stays as it is.
     *
     * @param  array<mixed>  $event
     * @return array<mixed>
     */
    public function addTo(array $event, Options $options): array
    {
        if (array_key_exists('user', $event) && $event['user'] === null) {
            return $event;
        }
        $given = is_array($event['user'] ?? null) ? $event['user'] : [];
        $isKnown = isset($given['id']);
        // A server can give another text, for example "unix:" for a Unix socket.
        $address = $options->sendUserIp ? filter_var($this->ipAddress, FILTER_VALIDATE_IP) : false;
        $found = array_filter([
            'id' => $isKnown ? null : $this->id,
            'email' => $options->sendUserEmail && ! $isKnown ? $this->email : null,
            'username' => $options->sendUserName && ! $isKnown ? $this->username : null,
            'name' => $options->sendUserName && ! $isKnown ? $this->name : null,
            'ip_address' => $address === false ? null : $address,
        ], static fn(int|string|null $value): bool => $value !== null);
        if ($found !== []) {
            $event['user'] = array_filter($given, static fn(mixed $value): bool => $value !== null) + $found;
        }

        return $event;
    }
}

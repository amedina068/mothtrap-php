<?php

declare(strict_types=1);

namespace Mothtrap;

use Mothtrap\Transport\SendResult;

/**
 * The result of Client::deploy(). It says if the server accepted the deploy,
 * and gives one line for people.
 */
final class DeployResult
{
    /**
     * @param  bool  $accepted  True when the server accepted the deploy item.
     * @param  string  $message  One line for people, for example for the output of a command.
     * @param  string|null  $code  The error code: an item code or an answer code of the server, or a code of the SDK for a local refusal (browser_key, missing_url_or_key, invalid_url, sdk_disabled, blocked, turned_off, no_client).
     * @param  string|null  $id  The item id of the deploy, when the SDK made the item.
     * @param  SendResult|null  $send  The result of the request, when the SDK sent one.
     */
    public function __construct(
        public readonly bool $accepted,
        public readonly string $message,
        public readonly ?string $code = null,
        public readonly ?string $id = null,
        public readonly ?SendResult $send = null,
    ) {}

    public function ok(): bool
    {
        return $this->accepted;
    }

    public static function refused(string $code, string $message, ?string $id = null, ?SendResult $send = null): self
    {
        return new self(false, $message, $code, $id, $send);
    }
}

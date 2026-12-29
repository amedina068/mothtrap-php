<?php

declare(strict_types=1);

namespace Mothtrap;

use Mothtrap\Scrub\Budget;

/**
 * The data that the app attaches to the next events: user, tags, contexts,
 * extra, fingerprint, level, transaction and breadcrumbs.
 */
final class Scope
{
    /** @var array<string, mixed>|null */
    private ?array $user = null;

    /** True after setUser(null). Then the SDK also does not add the user that it finds. */
    private bool $isUserRemoved = false;

    /** @var array<string, string> */
    private array $tags = [];

    /** @var array<string, array<string, mixed>> */
    private array $contexts = [];

    /** @var array<string, mixed> */
    private array $extra = [];

    /** @var list<string>|null */
    private ?array $fingerprint = null;

    private ?Level $level = null;

    private ?string $transaction = null;

    /** The breadcrumbs of a scope have this many bytes of JSON or less. */
    public const MAX_BREADCRUMB_BYTES = 256 * 1024;

    /** @var list<ScopeBreadcrumb> */
    private array $breadcrumbs = [];

    private int $breadcrumbBytes = 0;

    public function __construct(private int $maxBreadcrumbs = 50) {}

    /**
     * Sets the user. Each field that you give goes out: id, email, username,
     * name, ip_address and your own fields, which go to user.data. Passwords,
     * tokens and other credentials become [Filtered].
     *
     * An object, for example a model, gives only its id. Give null to remove
     * the user: the next events have no user and no IP address.
     *
     * @param  array<string, mixed>|object|null  $user
     */
    public function setUser(array|object|null $user): self
    {
        $this->user = is_object($user) ? UserFields::ofObject($user) : $user;
        $this->isUserRemoved = $user === null;

        return $this;
    }

    /**
     * @return array<string, mixed>|null
     */
    public function getUser(): ?array
    {
        return $this->user;
    }

    public function setTag(string $key, string|int|float|bool $value): self
    {
        $this->tags[$key] = is_bool($value) ? ($value ? 'true' : 'false') : (string) $value;

        return $this;
    }

    /**
     * @param  array<string, string|int|float|bool>  $tags
     */
    public function setTags(array $tags): self
    {
        foreach ($tags as $key => $value) {
            $this->setTag($key, $value);
        }

        return $this;
    }

    public function removeTag(string $key): self
    {
        unset($this->tags[$key]);

        return $this;
    }

    /**
     * Sets a context. A context must be an object (PROTOCOL.md, section 10).
     *
     * @param  array<string, mixed>|null  $context  Give null to remove it.
     */
    public function setContext(string $name, ?array $context): self
    {
        if ($context === null) {
            unset($this->contexts[$name]);
        } else {
            $this->contexts[$name] = $context;
        }

        return $this;
    }

    /**
     * @return array<string, mixed>|null
     */
    public function getContext(string $name): ?array
    {
        return $this->contexts[$name] ?? null;
    }

    public function setExtra(string $key, mixed $value): self
    {
        $this->extra[$key] = $value;

        return $this;
    }

    /**
     * Sets the grouping override. "{{ default }}" means the default hash.
     *
     * @param  list<string>|null  $fingerprint
     */
    public function setFingerprint(?array $fingerprint): self
    {
        $this->fingerprint = $fingerprint === [] ? null : $fingerprint;

        return $this;
    }

    public function setLevel(?Level $level): self
    {
        $this->level = $level;

        return $this;
    }

    /**
     * The level that setLevel() set, or null.
     */
    public function getLevel(): ?Level
    {
        return $this->level;
    }

    public function setTransaction(?string $transaction): self
    {
        $this->transaction = $transaction;

        return $this;
    }

    public function getTransaction(): ?string
    {
        return $this->transaction;
    }

    /**
     * Adds a breadcrumb. When the scope has too many breadcrumbs, or too many
     * bytes, the oldest ones go away.
     *
     * @param  array<string, mixed>  $breadcrumb
     */
    public function addBreadcrumb(array $breadcrumb): self
    {
        if ($this->maxBreadcrumbs === 0) {
            return $this;
        }
        $new = new ScopeBreadcrumb($breadcrumb);
        if ($new->bytes > self::MAX_BREADCRUMB_BYTES) {
            return $this;
        }
        $this->breadcrumbs[] = $new;
        $this->breadcrumbBytes += $new->bytes;
        while (count($this->breadcrumbs) > $this->maxBreadcrumbs || $this->breadcrumbBytes > self::MAX_BREADCRUMB_BYTES) {
            $this->breadcrumbBytes -= array_shift($this->breadcrumbs)->bytes ?? 0;
        }

        return $this;
    }

    /**
     * Scrubs each breadcrumb that is not scrubbed yet. The client calls it
     * before it applies the scope to an event. An app that has no error does
     * not pay for the scrub of its breadcrumbs.
     *
     * The newest breadcrumbs come first. They use a part of the budget of the event.
     * The client scrubs the others in the event, after the more important parts.
     *
     * @internal
     *
     * @param  callable(array<string, mixed>): array<string, mixed>  $scrub
     * @return array<int, array<string, mixed>>  The breadcrumbs that are scrubbed, with their index.
     */
    public function scrubBreadcrumbs(callable $scrub): array
    {
        $scrubbed = [];
        foreach (array_reverse($this->breadcrumbs, true) as $index => $breadcrumb) {
            if (! $breadcrumb->scrubbed && ! Budget::isLow()) {
                $refused = Budget::refused();
                $data = $scrub($breadcrumb->data);
                if (Budget::refused() === $refused && ! Budget::isOver()) {
                    $breadcrumb->data = $data;
                    $breadcrumb->scrubbed = true;
                }
            }
            if ($breadcrumb->scrubbed) {
                $scrubbed[$index] = $breadcrumb->data;
            }
        }

        return $scrubbed;
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function getBreadcrumbs(): array
    {
        return array_map(static fn(ScopeBreadcrumb $breadcrumb): array => $breadcrumb->data, $this->breadcrumbs);
    }

    public function clearBreadcrumbs(): self
    {
        $this->breadcrumbs = [];
        $this->breadcrumbBytes = 0;

        return $this;
    }

    /**
     * Removes all data. A queue worker calls it between two jobs.
     */
    public function clear(): self
    {
        $this->user = null;
        $this->isUserRemoved = false;
        $this->tags = [];
        $this->contexts = [];
        $this->extra = [];
        $this->fingerprint = null;
        $this->level = null;
        $this->transaction = null;

        return $this->clearBreadcrumbs();
    }

    /**
     * Applies the scope to an event. A value of the event wins over a value
     * of the scope.
     *
     * @param  array<mixed>  $event
     * @return array<mixed>
     */
    public function applyTo(array $event): array
    {
        if ($this->level !== null) {
            $event['level'] = $this->level->value;
        }
        if ($this->transaction !== null && ! isset($event['transaction'])) {
            $event['transaction'] = $this->transaction;
        }
        if ($this->fingerprint !== null && ! isset($event['fingerprint'])) {
            $event['fingerprint'] = $this->fingerprint;
        }
        if ($this->user !== null) {
            $event['user'] = self::joinUsers($event, $this->user);
        } elseif ($this->isUserRemoved) {
            $event += ['user' => null];
        }
        if ($this->tags !== []) {
            $eventTags = is_array($event['tags'] ?? null) ? $event['tags'] : [];
            $event['tags'] = $eventTags + $this->tags;
        }
        if ($this->contexts !== []) {
            $eventContexts = is_array($event['contexts'] ?? null) ? $event['contexts'] : [];
            // The SDK also writes to this context. The data of the app wins.
            if (isset($this->contexts['exception']) && is_array($eventContexts['exception'] ?? null)) {
                $eventContexts['exception'] = $this->contexts['exception'] + $eventContexts['exception'];
            }
            $event['contexts'] = $eventContexts + $this->contexts;
        }
        if ($this->extra !== []) {
            $eventExtra = is_array($event['extra'] ?? null) ? $event['extra'] : [];
            $event['extra'] = $eventExtra + $this->extra;
        }
        if ($this->breadcrumbs !== []) {
            $eventCrumbs = is_array($event['breadcrumbs'] ?? null) ? array_values($event['breadcrumbs']) : [];
            $event['breadcrumbs'] = array_slice([...$this->getBreadcrumbs(), ...$eventCrumbs], -100);
        }

        return $event;
    }

    /**
     * The user of the event gets the missing fields from the user of the
     * scope. Two users with two ids are two persons, so their fields stay
     * apart.
     *
     * @param  array<mixed>  $event
     * @param  array<string, mixed>  $user
     * @return array<mixed>|null
     */
    private static function joinUsers(array $event, array $user): ?array
    {
        if (! array_key_exists('user', $event)) {
            return $user;
        }
        $own = $event['user'];
        if (! is_array($own)) {
            return null;
        }
        // The id 7 and the id "7" are one person.
        if (isset($own['id'], $user['id'])) {
            $id = UserFields::text($own['id']);
            if ($id === null || $id !== UserFields::text($user['id'])) {
                return $own;
            }
        }

        return $own + $user;
    }
}

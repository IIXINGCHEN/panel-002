<?php

namespace App\Support\Integrations;

use RuntimeException;

/**
 * A provider call that didn't work, with a message a person can act on.
 * The message is shown as it is, so it never carries a secret.
 */
final class IntegrationFailed extends RuntimeException
{
    public const string CREDENTIALS = 'credentials';

    public const string PERMISSION = 'permission';

    public const string NOT_FOUND = 'not_found';

    public const string RATE_LIMITED = 'rate_limited';

    public const string UNAVAILABLE = 'unavailable';

    public const string INVALID = 'invalid';

    public const string CONFLICT = 'conflict';

    /** An address ServerOS won't send credentials to, like OpenBao at http://. Nothing was sent, so the account's sign-in isn't in doubt. */
    public const string INSECURE = 'insecure';

    /** @param  string|null  $field  the connect field it's about, when it's one the person can fix */
    public function __construct(string $message, public readonly string $reason = self::INVALID, public readonly ?int $status = null, public readonly ?string $field = null, public readonly ?string $hint = null)
    {
        parent::__construct($message);
    }

    /** A failure whose message is the panel's own fixed words, with nothing from the provider or the form in it. */
    public static function hint(string $message, string $reason = self::INVALID, ?int $status = null, ?string $field = null): self
    {
        return new self($message, $reason, $status, $field, $message);
    }

    /**
     * What a form that just sent a credential shows: its hint, or one of a
     * few fixed messages in the panel's words, chosen by the kind of
     * failure, never the message itself. That can hold a provider's own
     * words or details, and a provider can repeat what it was sent.
     */
    public function formMessage(string $provider): string
    {
        if ($this->hint !== null) {
            return $this->hint;
        }
        [$text, $replace] = match (true) {
            $this->reason === self::CREDENTIALS => [':provider turned these details down. Check they’re copied in full and still valid.', []],
            $this->reason === self::PERMISSION => [':provider says these details aren’t allowed to do that. Check their permissions.', []],
            $this->reason === self::UNAVAILABLE && $this->status === null => [':provider couldn’t be reached at that address. Check the address and try again.', []],
            $this->status === null => [':provider couldn’t use these details. Check them and try again.', []],
            $this->status >= 500 => [':provider isn’t answering properly right now. Try again in a few minutes.', []],
            default => [':provider turned the request down (HTTP :status).', ['status' => $this->status]],
        };
        $replace = ['provider' => $provider, ...$replace];

        return is_string($line = __($text, $replace)) ? $line : strtr($text, [':provider' => $provider, ':status' => (string) $this->status]);
    }

    public function refusedCredentials(): bool
    {
        return $this->reason === self::CREDENTIALS;
    }
}

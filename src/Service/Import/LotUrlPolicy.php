<?php

declare(strict_types=1);

namespace OERManager\Service\Import;

/**
 * TASK-072, spec section 2 rule 5: media and thumbnails are fetched only over https and only from the
 * hosts the operator allows. A host matches exactly; an allowed entry that starts with a dot
 * (`.gobiernodecanarias.org`) also matches its subdomains, never a look-alike suffix. Pure.
 */
final class LotUrlPolicy
{
    /** @var list<string> */
    private array $hosts;

    /** @param list<string> $hosts */
    public function __construct(array $hosts)
    {
        $this->hosts = array_values(array_filter(array_map(
            static fn (string $host): string => strtolower(trim($host)),
            $hosts
        ), static fn (string $host): bool => '' !== $host && '.' !== $host));
    }

    /** Null when $url may be fetched; otherwise the reason it may not. */
    public function refusal(string $url): ?string
    {
        $parts = parse_url($url);
        if (!is_array($parts) || 'https' !== strtolower((string) ($parts['scheme'] ?? ''))) {
            return 'not https';
        }
        if (isset($parts['user']) || isset($parts['pass']) || isset($parts['port'])) {
            return 'credentials or port in the URL';
        }
        $host = strtolower((string) ($parts['host'] ?? ''));
        foreach ($this->hosts as $allowed) {
            if ($host === ltrim($allowed, '.') || (str_starts_with($allowed, '.') && str_ends_with($host, $allowed))) {
                return null;
            }
        }
        return 'host not allowed';
    }
}

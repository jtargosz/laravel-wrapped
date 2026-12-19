<?php

namespace Jtargosz\Wrapped\Security;

/**
 * What an advisory database said about a list of packages.
 */
final class AdvisoryLookup
{
    /**
     * @param  array<string, list<Advisory>>  $advisories  package => advisories, for every package the database knows
     * @param  list<string>  $unknown  packages the database has no data on (private ones, other repositories)
     * @param  list<string>  $unchecked  packages that could not be asked about (offline, network error)
     * @param  string|null  $checkedAt  the oldest answer used, as an ISO date
     * @param  string|null  $error  why some packages are unchecked, without details from the server
     */
    public function __construct(
        public readonly array $advisories,
        public readonly array $unknown = [],
        public readonly array $unchecked = [],
        public readonly ?string $checkedAt = null,
        public readonly bool $fromCache = false,
        public readonly ?string $error = null,
    ) {}

    public function complete(): bool
    {
        return $this->unchecked === [];
    }
}

<?php

namespace App\Services\Organization;

use App\Models\CloudflareZone;
use App\Models\DnsDomain;
use App\Models\User;
use App\Models\Vendor;
use Illuminate\Validation\ValidationException;

/**
 * Restricts outbound domain/URL targets to domains owned by the active organization.
 * Global admins (users.is_admin) may target any host.
 */
class OrganizationDomainAccess
{
    /**
     * @param  list<string|null>  $targets  URLs or hostnames
     */
    public function assertCanUseTargets(User $actor, ?string $organizationId, array $targets, string $field = 'target'): void
    {
        foreach ($targets as $target) {
            if (! is_string($target) || trim($target) === '') {
                continue;
            }

            $this->assertCanUseTarget($actor, $organizationId, $target, $field);
        }
    }

    public function assertCanUseTarget(User $actor, ?string $organizationId, string $urlOrHost, string $field = 'target'): void
    {
        if ($actor->isAdmin()) {
            return;
        }

        if (! $organizationId) {
            throw ValidationException::withMessages([
                'organization_id' => 'Select an organization before running domain checks.',
            ]);
        }

        $host = $this->extractHost($urlOrHost);
        if ($host === null) {
            throw ValidationException::withMessages([
                $field => 'A valid domain or URL is required.',
            ]);
        }

        // Skip pure IPs / localhost for ownership (still blocked elsewhere for SSRF on public tools).
        if (filter_var($host, FILTER_VALIDATE_IP) || in_array($host, ['localhost', '127.0.0.1', '::1'], true)) {
            throw ValidationException::withMessages([
                $field => 'Only organization-owned domains can be used. IP targets are limited to admins.',
            ]);
        }

        if ($this->organizationOwnsHost($organizationId, $host)) {
            return;
        }

        throw ValidationException::withMessages([
            $field => 'This domain is not linked to your organization. Add it via DNS domains, Cloudflare assignment, or a vendor website — or ask an admin.',
        ]);
    }

    public function organizationOwnsHost(string $organizationId, string $host): bool
    {
        $host = $this->normalizeHost($host);
        if ($host === '') {
            return false;
        }

        foreach ($this->allowedHosts($organizationId) as $allowed) {
            if ($host === $allowed || str_ends_with($host, '.'.$allowed)) {
                return true;
            }
        }

        return false;
    }

    public function organizationOwnsUrl(string $organizationId, string $urlOrHost): bool
    {
        $host = $this->extractHost($urlOrHost);

        return $host !== null && $this->organizationOwnsHost($organizationId, $host);
    }

    /**
     * @return list<string>
     */
    public function allowedHosts(string $organizationId): array
    {
        $hosts = [];

        $zoneNames = CloudflareZone::query()
            ->where('organization_id', $organizationId)
            ->pluck('name');

        foreach ($zoneNames as $name) {
            $host = $this->extractHost((string) $name);
            if ($host !== null) {
                $hosts[] = $host;
            }
        }

        $dnsNames = DnsDomain::query()
            ->where('organization_id', $organizationId)
            ->pluck('name');

        foreach ($dnsNames as $name) {
            $host = $this->extractHost((string) $name);
            if ($host !== null) {
                $hosts[] = $host;
            }
        }

        $websites = Vendor::query()
            ->where('company_id', $organizationId)
            ->whereNotNull('website')
            ->pluck('website');

        foreach ($websites as $website) {
            $host = $this->extractHost((string) $website);
            if ($host !== null) {
                $hosts[] = $host;
            }
        }

        return array_values(array_unique($hosts));
    }

    public function extractHost(string $urlOrHost): ?string
    {
        $value = trim($urlOrHost);
        if ($value === '') {
            return null;
        }

        // Strip path-style accidental input without scheme
        if (! str_contains($value, '://')) {
            // hostname or hostname/path
            if (str_contains($value, '/') || str_contains($value, '?')) {
                $value = 'https://'.$value;
            } else {
                return $this->normalizeHost($value) ?: null;
            }
        }

        $host = parse_url($value, PHP_URL_HOST);
        if (! is_string($host) || $host === '') {
            return null;
        }

        return $this->normalizeHost($host) ?: null;
    }

    private function normalizeHost(string $host): string
    {
        $host = strtolower(trim($host));
        $host = rtrim($host, '.');

        if (str_starts_with($host, 'www.')) {
            $host = substr($host, 4);
        }

        return $host;
    }
}

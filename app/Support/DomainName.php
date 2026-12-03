<?php

namespace App\Support;

use Closure;
use Illuminate\Validation\Rule;

/**
 * Normalization and validation rules shared by every form that assigns a tenant domain.
 */
final class DomainName
{
    private const HOSTNAME_PATTERN = '/^(?=.{1,253}$)(?:[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?$/';

    public const LABEL_PATTERN = '/^[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?$/';

    public static function normalize(mixed $value): mixed
    {
        if (! is_string($value)) {
            return $value;
        }

        return rtrim(strtolower(trim($value)), '.');
    }

    public static function platformDomain(): string
    {
        return self::normalize((string) config('platform.domain'));
    }

    public static function platformHost(string $label): string
    {
        return $label.'.'.self::platformDomain();
    }

    public static function isUnderPlatformDomain(string $host): bool
    {
        $platform = self::platformDomain();

        return $host === $platform || str_ends_with($host, '.'.$platform);
    }

    /**
     * The first label of a host that sits directly under the platform domain or a central
     * domain, e.g. "admin" for "admin.platform.test".
     */
    public static function reservedLabel(string $host): ?string
    {
        $parents = array_unique([self::platformDomain(), ...config('tenancy.central_domains', [])]);

        foreach ($parents as $parent) {
            $suffix = '.'.self::normalize((string) $parent);

            if (! str_ends_with($host, $suffix)) {
                continue;
            }

            $label = substr($host, 0, -strlen($suffix));

            if (! str_contains($label, '.') && TenantId::isReserved($label)) {
                return $label;
            }
        }

        return null;
    }

    /**
     * @return array{cname_target: string, a_record: ?string}
     */
    public static function dnsTarget(): array
    {
        return [
            'cname_target' => self::normalize((string) (config('platform.dns.cname_target') ?: self::platformDomain())),
            'a_record' => config('platform.dns.a_record') ?: null,
        ];
    }

    /**
     * @return array<int, mixed>
     */
    public static function rules(): array
    {
        return [
            'string',
            'max:253',
            'regex:'.self::HOSTNAME_PATTERN,
            function (string $attribute, mixed $value, Closure $fail): void {
                if (filter_var($value, FILTER_VALIDATE_IP) !== false) {
                    $fail('The :attribute must be a domain name, not an IP address.');
                }
            },
            Rule::notIn(config('tenancy.central_domains', [])),
            function (string $attribute, mixed $value, Closure $fail): void {
                if (is_string($value) && ($label = self::reservedLabel($value)) !== null) {
                    $fail('The :attribute uses the reserved name "'.$label.'".');
                }
            },
            Rule::unique('domains', 'domain'),
        ];
    }
}

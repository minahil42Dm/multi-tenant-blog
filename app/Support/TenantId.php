<?php

namespace App\Support;

use App\Models\Tenant;
use Closure;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Throwable;

/**
 * Admin-chosen tenant IDs. The ID names the tenant database ("tenant{id}") and storage
 * folder, so it must stay a valid database identifier and can never change once created.
 * Tenants created before IDs were chosen keep their generated UUIDs.
 */
final class TenantId
{
    public const PATTERN = '/^[a-z0-9]+(?:-[a-z0-9]+)*$/';

    private const MYSQL_IDENTIFIER_LIMIT = 64;

    public static function maxLength(): int
    {
        return self::MYSQL_IDENTIFIER_LIMIT
            - strlen((string) config('tenancy.database.prefix'))
            - strlen((string) config('tenancy.database.suffix'));
    }

    public static function suggest(string $name): string
    {
        return trim(Str::limit(Str::slug($name), self::maxLength(), ''), '-');
    }

    /**
     * @return array<int, string>
     */
    public static function reserved(): array
    {
        return config('platform.reserved_names', []);
    }

    public static function isReserved(string $name): bool
    {
        return in_array($name, self::reserved(), true);
    }

    /**
     * Whether a database already exists under this ID's tenant database name. Creating a tenant
     * over such a database would fail, and the rollback would then drop the existing database.
     */
    public static function databaseExists(string $id): bool
    {
        $tenant = new Tenant(['id' => $id]);
        $database = $tenant->database();

        return $database->manager()->databaseExists($database->getName());
    }

    /**
     * @return array<int, mixed>
     */
    public static function rules(): array
    {
        return [
            'required',
            'string',
            'max:'.self::maxLength(),
            'regex:'.self::PATTERN,
            Rule::notIn(self::reserved()),
            Rule::unique('tenants', 'id'),
            function (string $attribute, mixed $value, Closure $fail): void {
                if (! is_string($value) || preg_match(self::PATTERN, $value) !== 1) {
                    return;
                }

                try {
                    $exists = self::databaseExists($value);
                } catch (Throwable $exception) {
                    report($exception);
                    $fail('The :attribute could not be checked against existing databases. Please try again.');

                    return;
                }

                if ($exists) {
                    $fail('A database for this :attribute already exists. Choose a different :attribute.');
                }
            },
        ];
    }
}

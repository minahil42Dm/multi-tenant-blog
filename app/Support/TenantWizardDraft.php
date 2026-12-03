<?php

namespace App\Support;

/**
 * Remembers a central admin's in-progress tenant wizard. Validation does not create a
 * tenant; the answers live in the session so a full page load can restore them.
 */
final class TenantWizardDraft
{
    public const SESSION_KEY = 'tenant_wizard_draft';

    private const REVIEW_STEP = 5;

    /** @var array<int, string> */
    private const FIELDS = [
        'name',
        'tenant_id',
        'subdomain',
        'custom_domain',
        'primary_domain',
        'admin_name',
        'admin_email',
        'app_name',
        'brand_color',
        'accent_color',
    ];

    /**
     * @param  array<string, mixed>  $fields
     */
    public static function remember(int $step, array $fields): void
    {
        $current = session(self::SESSION_KEY, []);
        $completed = max($step, (int) ($current['completed'] ?? 0));

        session([
            self::SESSION_KEY => [
                'completed' => $completed,
                'fields' => array_merge($current['fields'] ?? [], self::only($fields)),
            ],
        ]);
    }

    /**
     * @return array{step: int, reached: int, fields: array<string, string>}|null
     */
    public static function forPage(): ?array
    {
        $draft = session(self::SESSION_KEY);

        if (! is_array($draft) || ($draft['fields'] ?? []) === []) {
            return null;
        }

        $next = min(max((int) ($draft['completed'] ?? 0) + 1, 1), self::REVIEW_STEP);

        return [
            'step' => $next,
            'reached' => $next,
            'fields' => self::only($draft['fields']),
        ];
    }

    public static function forget(): void
    {
        session()->forget(self::SESSION_KEY);
    }

    /**
     * @param  array<string, mixed>  $fields
     * @return array<string, string>
     */
    private static function only(array $fields): array
    {
        $clean = [];

        foreach (self::FIELDS as $field) {
            if (! array_key_exists($field, $fields) || ! is_string($fields[$field])) {
                continue;
            }

            $clean[$field] = $fields[$field];
        }

        return $clean;
    }
}

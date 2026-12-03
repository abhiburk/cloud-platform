<?php

declare(strict_types=1);

namespace Modules\Notifications\Application;

use Modules\Notifications\Domain\EmailTemplate;

/**
 * Customer emails from their templates (docs/ADMIN_PLAN.md §7.6): each sender names its email by a key and passes its
 * variables; the template (staff's wording, else EmailCatalog's default) is filled in. An email without a key keeps
 * its built-in text.
 */
final class EmailTemplates
{
    /**
     * The subject and paragraphs of an email from its template (staff's wording, else the default), null for an email
     * without one (the built-in text is sent).
     *
     * @param  array<string, string|int|float|null>  $vars
     * @return array{subject: string, lines: list<string>}|null
     */
    public static function render(?string $key, array $vars): ?array
    {
        if ($key === null) {
            return null;
        }
        $template = EmailTemplate::query()->whereKey($key)->first();
        $default = EmailCatalog::all()[$key] ?? null;
        $subject = $template->subject ?? $default['subject'] ?? null;
        $body = $template->body ?? $default['body'] ?? null;

        return $subject === null || $body === null ? null : self::fill($subject, $body, $vars);
    }

    /**
     * @param  array<string, string|int|float|null>  $vars
     * @return array{subject: string, lines: list<string>}
     */
    public static function fill(string $subject, string $body, array $vars): array
    {
        // Plain text in, plain text out: the mail layout escapes it. Unknown {{names}} are left out.
        $put = static fn (string $text): string => (string) preg_replace_callback('/\{\{\s*([a-z_]+)\s*\}\}/', static fn (array $m): string => (string) ($vars[$m[1]] ?? ''), $text);
        $lines = array_values(array_filter(array_map('trim', preg_split('/\R{2,}/', $put($body)) ?: []), static fn (string $l): bool => $l !== ''));

        return ['subject' => trim($put($subject)), 'lines' => $lines];
    }
}

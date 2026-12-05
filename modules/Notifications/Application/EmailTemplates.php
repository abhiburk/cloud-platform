<?php

declare(strict_types=1);

namespace Modules\Notifications\Application;

use Filament\Forms\Components\RichEditor\RichContentRenderer;
use Illuminate\Contracts\Support\Htmlable;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Support\Facades\Storage;
use Modules\Notifications\Domain\EmailTemplate;
use Modules\Notifications\Domain\EmailTemplateTranslation;
use Modules\Site\Domain\Brand;
use Modules\Site\Domain\LegalDocument;
use Modules\Site\Domain\LegalKind;

/**
 * Every email the portal sends, from its template (docs/PLATFORM_SETTINGS_PLAN.md §2): staff's wording (rich text)
 * or EmailCatalog's default, its variables filled in (as text: never HTML), in the branded layout (logo, colour,
 * button, footer with the company, support and why it was sent) with a plain-text version alongside.
 */
final class EmailTemplates
{
    /** The theme's accent colour for buttons and the header line (themes stay curated: Branding → theme). */
    private const array THEME_COLOURS = ['workspace' => '#0f766e'];

    /**
     * @param  array<string, string|int|float|Htmlable|null>  $vars  the email's variables (STANDARD ones are added; Htmlable: already safe HTML)
     * @param  array{0: string, 1: string}|null  $button  [label, absolute URL]
     * @param  string|null  $why  the footer's "why you got this" line (null: the template category's)
     */
    public static function mail(string $key, array $vars, ?array $button = null, ?string $why = null): MailMessage
    {
        $email = self::render($key, $vars);
        $brand = Brand::current();

        $mail = (new MailMessage)->subject($email['subject']);
        if ($button !== null) {
            $mail->action($button[0], $button[1]);   // the layout draws it; kept on the message for its readers
        }

        return $mail->view(['emails.branded', 'emails.branded-text'], [
            'html' => $email['html'], 'text' => $email['text'], 'button' => $button, 'brand' => $brand,
            'logo' => $brand->logo_path === null ? null : Storage::disk('public')->url($brand->logo_path),
            'colour' => self::THEME_COLOURS[$brand->theme] ?? self::THEME_COLOURS['workspace'],
            'why' => $why ?? self::why(EmailCatalog::all()[$key]['category'] ?? ''),
            'portal' => rtrim((string) config('app.frontend_url'), '/'),
            'legal' => array_values(array_filter(array_map(static fn (LegalDocument $d): ?array => in_array($d->kind, [LegalKind::Terms, LegalKind::Privacy], true)
                ? [$d->title, $d->external_url ?? rtrim((string) config('app.frontend_url'), '/').'/legal/'.$d->kind->slug()] : null, LegalDocument::allCurrent()))),
        ]);
    }

    /**
     * Subject, HTML and text of an email (staff's wording, else the default) with its variables.
     *
     * @param  array<string, string|int|float|Htmlable|null>  $vars
     * @return array{subject: string, html: string, text: string}
     */
    public static function render(string $key, array $vars, ?string $locale = null): array
    {
        $default = EmailCatalog::all()[$key] ?? throw new \InvalidArgumentException("No email template {$key}.");
        $template = EmailTemplate::query()->whereKey($key)->first();
        // The person's language (Laravel sends a notification in its notifiable's preferred locale), else English.
        $locale = $locale ?? app()->getLocale();
        $translation = $locale === 'en' ? null : EmailTemplateTranslation::query()->where('key', $key)->where('locale', $locale)->first();
        $values = self::values($key, $vars);
        $html = self::toHtml($translation->body ?? $template->body ?? $default['body']);
        // Filled and sanitised by Filament's renderer; the tags' wrappers go, empty paragraphs (an empty variable) too.
        $filled = RichContentRenderer::make($html)->mergeTags($values)->toHtml();
        $filled = (string) preg_replace(['#<span data-type="mergeTag"[^>]*>(.*?)</span>#s', '#<p>\s*</p>#'], ['$1', ''], $filled);

        return [
            'subject' => trim((string) preg_replace_callback('/\{\{\s*([a-z_]+)\s*\}\}/', static fn (array $m): string => strip_tags(($v = $values[$m[1]] ?? '') instanceof Htmlable ? $v->toHtml() : $v), $translation->subject ?? $template->subject ?? $default['subject'])),
            'html' => $filled,
            'text' => self::toText($filled),
        ];
    }

    /**
     * Every variable an email knows (empty when the sender has none, so no tag is left in the text), with the
     * standard ones (brand, support email, portal link) and the sender's.
     *
     * @param  array<string, string|int|float|Htmlable|null>  $vars
     * @return array<string, string|Htmlable>
     */
    public static function values(string $key, array $vars): array
    {
        $default = EmailCatalog::all()[$key] ?? throw new \InvalidArgumentException("No email template {$key}.");
        $brand = Brand::current();

        return [...array_fill_keys(array_keys($default['variables']), ''), 'brand' => $brand->name, 'support_email' => (string) ($brand->support_email ?? ''),
            'link' => rtrim((string) config('app.frontend_url'), '/').'/', ...array_map(static fn (mixed $v): string|Htmlable => $v instanceof Htmlable ? $v : (string) $v, $vars)];
    }

    /**
     * A text template (SMS, WhatsApp, push) with its variables: {{name}} → the value, HTML values as their words.
     *
     * @param  array<string, string|Htmlable>  $values
     */
    public static function fillText(string $text, array $values): string
    {
        return trim((string) preg_replace_callback('/\{\{\s*([a-z_]+)\s*\}\}/', static function (array $m) use ($values): string {
            $v = $values[$m[1]] ?? '';

            return $v instanceof Htmlable ? trim(html_entity_decode(strip_tags($v->toHtml()), ENT_QUOTES | ENT_HTML5)) : $v;
        }, $text));
    }

    /**
     * Rich-text HTML of a template's text: staff's wording is HTML already; the defaults (and wording saved before
     * the rich editor) are plain text with blank-line paragraphs, **bold**, "- " lists and {{variables}}.
     */
    public static function toHtml(string $text): string
    {
        if (str_starts_with(ltrim($text), '<')) {
            return $text;
        }
        $inline = static fn (string $line): string => (string) preg_replace(
            ['/\*\*(.+?)\*\*/', '/\{\{\s*([a-z_]+)\s*\}\}/'],
            ['<strong>$1</strong>', '<span data-type="mergeTag" data-id="$1"></span>'],
            e($line));
        $html = '';
        foreach (preg_split('/\R{2,}/', trim($text)) ?: [] as $paragraph) {
            $lines = preg_split('/\R/', trim($paragraph)) ?: [];
            if ($lines !== [] && array_filter($lines, static fn (string $l): bool => ! str_starts_with(ltrim($l), '- ')) === []) {
                $html .= '<ul>'.implode('', array_map(static fn (string $l): string => '<li><p>'.$inline(substr(ltrim($l), 2)).'</p></li>', $lines)).'</ul>';

                continue;
            }
            $html .= '<p>'.implode('<br>', array_map($inline, $lines)).'</p>';
        }

        return $html;
    }

    /** The plain-text version: paragraphs apart, "- " list items, links as "text (url)". */
    private static function toText(string $html): string
    {
        $text = (string) preg_replace(['#<a [^>]*href="([^"]*)"[^>]*>(.*?)</a>#s', '#<li[^>]*>\s*(?:<p>)?(.*?)(?:</p>)?\s*</li>#s', '#</(p|h[1-6]|ul|ol)>#', '#<br\s*/?>#'],
            ['$2 ($1)', "- $1\n", "\n\n", "\n"], $html);
        $text = html_entity_decode(strip_tags($text), ENT_QUOTES | ENT_HTML5);

        return trim((string) preg_replace(["/[ \t]+\n/", "/\n{3,}/"], ["\n", "\n\n"], $text));
    }

    private static function why(string $category): string
    {
        return match ($category) {
            'Security', 'Account' => 'You got this email because it concerns your account\'s sign-in and security.',
            'Staff' => 'You got this email as a member of the team running this portal.',
            'Billing' => 'You got this email because you manage billing for this organization.',
            default => 'You got this email because of activity in your organization.',
        };
    }
}

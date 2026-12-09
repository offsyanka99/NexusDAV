<?php

namespace App\Services\Mail;

use App\Services\DiagnosticsSummary;
use App\Support\LocaleCatalog;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * The uploaded email templates (PR 114), one row per name and language.
 * The name decides which mail a template replaces. For a recipient the
 * template in their language is used, then the one for any language, then
 * the built-in text. A row that no longer reads is skipped, so a mail
 * always goes out.
 */
class MailTemplates
{
    public const MAX_BYTES = 32768;

    public const ADMIN_SUMMARY = 'template_admin_summary';

    public const DAILY_AGENDA = 'template_daily_agendas';

    public const SHARE = 'template_share';

    public const INVITATION = 'template_invitation';

    public const REMINDER = 'template_reminder';

    public const SIGN_IN = 'template_sign_in';

    public const LOCKOUT = 'template_lockout';

    public const PASSWORD_RESET = 'template_password_reset';

    public const NEW_ACCOUNT = 'template_new_account';

    /**
     * Each name with the values its mail offers, the lists and the fields
     * of their items, and the fields that keep their line breaks.
     *
     * @var array<string, array{fields: list<string>, sections?: array<string, list<string>>, multiline?: list<string>}>
     */
    public const DEFINITIONS = [
        self::ADMIN_SUMMARY => ['fields' => ['new_users', 'failed_signins', 'failed_jobs', 'disk', 'hours']],
        self::DAILY_AGENDA => ['fields' => ['name'], 'sections' => ['events' => ['day', 'time', 'title'], 'tasks' => ['title', 'due']]],
        self::SHARE => ['fields' => ['owner', 'name', 'kind', 'access']],
        self::INVITATION => ['fields' => ['kind', 'title', 'when', 'where', 'description', 'organizer'], 'multiline' => ['description']],
        self::REMINDER => ['fields' => ['title', 'when', 'where', 'description'], 'multiline' => ['description']],
        self::SIGN_IN => ['fields' => ['username', 'panel', 'time', 'zone']],
        self::LOCKOUT => ['fields' => ['username', 'minutes']],
        self::PASSWORD_RESET => ['fields' => ['username', 'minutes', 'url']],
        self::NEW_ACCOUNT => ['fields' => ['username', 'minutes', 'url']],
    ];

    /**
     * These cannot drop the only link of their mail.
     */
    private const NEEDS_URL = [self::PASSWORD_RESET, self::NEW_ACCOUNT];

    public static function label(string $name): string
    {
        return match ($name) {
            self::ADMIN_SUMMARY => __('Daily server summary'),
            self::DAILY_AGENDA => __('Daily agenda'),
            self::SHARE => __('Share notice'),
            self::INVITATION => __('Invitation'),
            self::REMINDER => __('Reminder'),
            self::SIGN_IN => __('Sign-in notice'),
            self::LOCKOUT => __('Lockout notice'),
            self::PASSWORD_RESET => __('Password reset'),
            self::NEW_ACCOUNT => __('New account'),
            default => $name,
        };
    }

    /**
     * The placeholders of a name, as the upload form lists them.
     */
    public static function placeholders(string $name): string
    {
        $definition = self::DEFINITIONS[$name] ?? ['fields' => []];
        $parts = array_map(fn (string $field): string => '{{'.$field.'}}', $definition['fields']);

        foreach ($definition['sections'] ?? [] as $list => $fields) {
            $parts[] = '{{#'.$list.'}} '.implode(' ', array_map(fn (string $field): string => '{{'.$field.'}}', $fields)).' {{/'.$list.'}}';
        }

        return implode(', ', $parts);
    }

    /**
     * "Any" for no locale, else the language's name.
     */
    public static function languageLabel(string $locale): string
    {
        return $locale === '' ? __('Any') : (app(LocaleCatalog::class)->all()[$locale] ?? $locale);
    }

    /**
     * Inline styles of the HTML part, since many mail clients drop a style
     * sheet. No text or background colour, so a dark client stays readable.
     */
    private const STYLES = [
        'h1' => 'margin:0 0 16px;font-size:22px;line-height:1.3;font-weight:700',
        'h2' => 'margin:24px 0 8px;font-size:18px;line-height:1.3;font-weight:600',
        'h3' => 'margin:20px 0 8px;font-size:16px;line-height:1.3;font-weight:600',
        'p' => 'margin:0 0 12px',
        'ul' => 'margin:0 0 12px;padding-left:24px',
        'ol' => 'margin:0 0 12px;padding-left:24px',
        'li' => 'margin:2px 0',
        'blockquote' => 'margin:16px 0;padding:12px 16px 0;border-left:3px solid #9ca3af;color:#6b7280',
        'table' => 'margin:0 0 16px;border-collapse:collapse',
        'th' => 'padding:6px 12px;border:1px solid #9ca3af;font-weight:600;text-align:left',
        'td' => 'padding:6px 12px;border:1px solid #9ca3af;text-align:left',
        'pre' => 'margin:0 0 12px;padding:8px 12px;border:1px solid #9ca3af;border-radius:4px;white-space:pre-wrap',
        'code' => 'font-family:ui-monospace,SFMono-Regular,Menlo,Consolas,monospace;font-size:13px',
        'hr' => 'margin:20px 0;border:0;border-top:1px solid #9ca3af',
        'a' => 'color:#3b82f6;text-decoration:underline',
    ];

    /**
     * The HTML part around the rendered Markdown.
     */
    public static function document(string $html): string
    {
        return "<!DOCTYPE html>\n<html><head><meta charset=\"utf-8\">"
            .'<meta name="viewport" content="width=device-width, initial-scale=1"><meta name="color-scheme" content="light dark">'
            ."</head><body style=\"margin:0;padding:16px\">\n"
            .'<div style="max-width:640px;font-family:-apple-system,BlinkMacSystemFont,\'Segoe UI\',Roboto,Helvetica,Arial,sans-serif;font-size:15px;line-height:1.5">'
            ."\n".self::styled($html)."</div>\n</body></html>\n";
    }

    /**
     * The rendered Markdown with an inline style on each element. Text and
     * attribute values are escaped by the renderer, so every `<` here starts
     * one of its own tags.
     */
    public static function styled(string $html): string
    {
        return (string) preg_replace_callback(
            '/<('.implode('|', array_keys(self::STYLES)).')(?=[\s>\/])([^>]*)>/',
            function (array $tag): string {
                $style = self::STYLES[$tag[1]];

                if (preg_match('/\salign="(left|center|right)"/', $tag[2], $align) === 1) {
                    $style = (string) preg_replace('/text-align:left$/', 'text-align:'.$align[1], $style);
                }

                return '<'.$tag[1].' style="'.$style.'"'.$tag[2].'>';
            },
            $html,
        );
    }

    /**
     * Why the body cannot be saved under the name, or null.
     */
    public function problem(string $name, string $body): ?string
    {
        if (! isset(self::DEFINITIONS[$name])) {
            return __('This is not a template name.');
        }

        if (strlen($body) > self::MAX_BYTES) {
            return __('The template is larger than 32 KB.');
        }

        if (! mb_check_encoding($body, 'UTF-8') || str_contains($body, "\0")) {
            return __('The template is not UTF-8 text.');
        }

        try {
            $template = $this->read($name, $body);
        } catch (InvalidArgumentException $exception) {
            return $exception->getMessage();
        }

        if (in_array($name, self::NEEDS_URL, true) && ! $template->uses('url')) {
            return __('This template must contain {{url}}: it is the only link of the mail.');
        }

        return null;
    }

    /**
     * Saves the body for the name and language, in place of the row that had
     * them.
     *
     * @throws InvalidArgumentException with the translated reason
     */
    public function save(string $name, string $locale, string $body): void
    {
        $problem = $this->problem($name, $body);

        if ($problem !== null) {
            throw new InvalidArgumentException($problem);
        }

        if ($locale !== '' && ! app(LocaleCatalog::class)->supports($locale)) {
            throw new InvalidArgumentException(__('This is not a language of the server.'));
        }

        $now = now();
        $updated = DB::table('mail_templates')->where('name', $name)->where('locale', $locale)->update(['body' => $body, 'updated_at' => $now]);

        if ($updated === 0) {
            DB::table('mail_templates')->insert(['name' => $name, 'locale' => $locale, 'body' => $body, 'created_at' => $now, 'updated_at' => $now]);
        }
    }

    public function remove(int $id): bool
    {
        return DB::table('mail_templates')->where('id', $id)->delete() > 0;
    }

    /**
     * @return list<array{id: int, name: string, locale: string, body: string, updated_at: string}>
     */
    public function rows(): array
    {
        return DB::table('mail_templates')->orderBy('name')->orderBy('locale')->get()
            ->map(fn (object $row): array => [
                'id' => (int) $row->id,
                'name' => (string) $row->name,
                'locale' => (string) $row->locale,
                'body' => (string) $row->body,
                'updated_at' => (string) $row->updated_at,
            ])->all();
    }

    /**
     * The template a recipient with $locale gets for the name, or null.
     */
    public function find(string $name, string $locale): ?string
    {
        $body = DB::table('mail_templates')
            ->where('name', $name)
            ->whereIn('locale', [$locale, ''])
            ->orderByDesc('locale')
            ->value('body');

        return is_string($body) ? $body : null;
    }

    /**
     * The message with the subject, text and HTML of the template, when one
     * is saved for the name; else the message as built.
     *
     * @param  array<string, string|int>  $values
     * @param  array<string, list<array<string, string>>>  $lists
     */
    public function apply(MailMessage $message, string $name, string $locale, array $values, array $lists = []): MailMessage
    {
        $body = $this->find($name, $locale);

        if ($body === null) {
            return $message;
        }

        try {
            $filled = $this->read($name, $body)->fill($values, $lists);
        } catch (InvalidArgumentException) {
            return $message;
        }

        $message->subject = $filled['subject'] ?? $message->subject;
        $message->text = $filled['text'];
        $message->html = self::document($filled['html']);

        return $message;
    }

    /**
     * The body filled with the sample values of the name.
     *
     * @return array{subject: ?string, text: string, html: string}
     *
     * @throws InvalidArgumentException with the translated reason
     */
    public function preview(string $name, string $body, string $locale): array
    {
        [$values, $lists] = $this->sample($name, $locale);

        return $this->read($name, $body)->fill($values, $lists);
    }

    /**
     * Fixed values for Preview and Send test: two events and one task for
     * the agenda, fixed counts for the summary.
     *
     * @return array{array<string, string|int>, array<string, list<array<string, string>>>}
     */
    public function sample(string $name, string $locale): array
    {
        $today = CarbonImmutable::now()->locale($locale);
        $url = rtrim((string) config('app.url'), '/');

        return match ($name) {
            self::ADMIN_SUMMARY => [['new_users' => 2, 'failed_signins' => 5, 'failed_jobs' => 0, 'disk' => self::diskWord('ok', $locale), 'hours' => DiagnosticsSummary::WINDOW_HOURS], []],
            self::DAILY_AGENDA => [['name' => 'Ada Lovelace'], [
                'events' => [
                    ['day' => $today->isoFormat('dddd, ll'), 'time' => '09:00', 'title' => __('Team meeting', [], $locale)],
                    ['day' => $today->addDay()->isoFormat('dddd, ll'), 'time' => '14:30', 'title' => __('Dentist', [], $locale)],
                ],
                'tasks' => [
                    ['title' => __('Send the report', [], $locale), 'due' => $today->subDay()->isoFormat('ll')],
                ],
            ]],
            self::SHARE => [['owner' => 'Ada Lovelace (ada)', 'name' => __('Work', [], $locale), 'kind' => self::kindWord(true, $locale), 'access' => self::accessWord(true, $locale)], []],
            self::INVITATION => [['kind' => self::invitationWord(Invitations::NEW, $locale), 'title' => __('Team meeting', [], $locale), 'when' => $today->setTime(9, 0)->format('Y-m-d H:i'), 'where' => __('Room 2', [], $locale), 'description' => __('Bring the slides.', [], $locale), 'organizer' => 'Ada Lovelace'], []],
            self::REMINDER => [['title' => __('Team meeting', [], $locale), 'when' => $today->setTime(9, 0)->format('Y-m-d H:i'), 'where' => __('Room 2', [], $locale), 'description' => __('Bring the slides.', [], $locale)], []],
            self::SIGN_IN => [['username' => 'ada', 'panel' => self::panelWord('portal', $locale), 'time' => $today->format('Y-m-d H:i'), 'zone' => (string) config('app.timezone')], []],
            self::LOCKOUT => [['username' => 'ada', 'minutes' => 15], []],
            default => [['username' => 'ada', 'minutes' => 60, 'url' => $url], []],
        };
    }

    /**
     * Every row, for the settings export.
     *
     * @return list<array{name: string, locale: ?string, body: string}>
     */
    public function export(): array
    {
        return array_map(fn (array $row): array => [
            'name' => $row['name'],
            'locale' => $row['locale'] === '' ? null : $row['locale'],
            'body' => $row['body'],
        ], $this->rows());
    }

    /**
     * A template of a settings file as save() takes it, or null when it
     * cannot be saved.
     *
     * @return array{name: string, locale: string, body: string}|null
     */
    public function entry(mixed $template): ?array
    {
        if (! is_array($template)) {
            return null;
        }

        $name = $template['name'] ?? null;
        $locale = $template['locale'] ?? null;
        $body = $template['body'] ?? null;

        if (! is_string($name) || ! is_string($body) || ($locale !== null && ! is_string($locale))) {
            return null;
        }

        $locale ??= '';

        if ($this->problem($name, $body) !== null || ($locale !== '' && ! app(LocaleCatalog::class)->supports($locale))) {
            return null;
        }

        return ['name' => $name, 'locale' => $locale, 'body' => $body];
    }

    /**
     * The templates of a settings file in place of every saved one. An entry
     * that cannot be saved is skipped.
     *
     * @param  list<mixed>  $templates
     * @return array{saved: int, skipped: int}
     */
    public function replace(array $templates): array
    {
        $entries = array_values(array_filter(array_map($this->entry(...), $templates)));

        DB::transaction(function () use ($entries): void {
            DB::table('mail_templates')->delete();

            foreach ($entries as $entry) {
                $this->save($entry['name'], $entry['locale'], $entry['body']);
            }
        });

        return ['saved' => count($entries), 'skipped' => count($templates) - count($entries)];
    }

    public static function diskWord(string $state, string $locale): string
    {
        return match ($state) {
            'ok' => __('OK', [], $locale),
            'low' => __('low', [], $locale),
            default => __('unavailable', [], $locale),
        };
    }

    public static function kindWord(bool $calendar, string $locale): string
    {
        return $calendar ? __('calendar', [], $locale) : __('address book', [], $locale);
    }

    public static function accessWord(bool $readOnly, string $locale): string
    {
        return $readOnly ? __('read only', [], $locale) : __('read and write', [], $locale);
    }

    public static function invitationWord(string $kind, string $locale): string
    {
        return match ($kind) {
            Invitations::NEW => __('new', [], $locale),
            Invitations::UPDATE => __('update', [], $locale),
            default => __('cancel', [], $locale),
        };
    }

    public static function panelWord(string $panel, string $locale): string
    {
        return $panel === 'admin' ? __('admin panel', [], $locale) : __('user portal', [], $locale);
    }

    /**
     * @throws InvalidArgumentException with the translated reason
     */
    private function read(string $name, string $body): MailTemplate
    {
        $definition = self::DEFINITIONS[$name];

        return new MailTemplate($body, $definition['fields'], $definition['sections'] ?? [], $definition['multiline'] ?? []);
    }
}

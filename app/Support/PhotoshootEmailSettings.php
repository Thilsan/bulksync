<?php

namespace App\Support;

use App\Models\ProductRequest;
use App\Models\Setting;
use App\Notifications\ProductRequestItSupportMapping;

/**
 * Who a scheduled-shoot email goes to, and what it says, per category.
 *
 * One JSON setting: a default message, plus for each category optional To and
 * CC addresses and an optional message of its own. A category with nothing set
 * falls back to the default message and to the "everyone" addresses, so the
 * coordinator only fills in what differs.
 *
 * The text uses {tokens} (see TOKENS) that the drawer fills from the shoot.
 */
class PhotoshootEmailSettings
{
    public const KEY = 'pcr_photoshoot_email';

    /** Shown under the message box so people know what they can write. */
    public const TOKENS = [
        '{name}', '{reference}', '{brand}', '{category}', '{skus}',
        '{date}', '{time}', '{location}', '{launch}', '{notes}', '{sender}',
    ];

    public const DEFAULT_SUBJECT = 'Photoshoot scheduled: {name} ({reference})';

    public const DEFAULT_BODY = <<<'TXT'
Hello,

The photoshoot for {name} ({reference}) has been scheduled.

Brand: {brand} / {category}
SKUs: {skus}
Date: {date}
Time: {time}
Location: {location}
Online launch: {launch}

Notes: {notes}

Please let me know if anything needs to change.

Regards,
{sender}
TXT;

    /** The key under which addresses for "every category" are kept. */
    public const ALL = '*';

    /** @return array{subject: string, body: string, categories: array<string, array{to: string, cc: string, subject: string, body: string}>} */
    public static function load(): array
    {
        $saved = json_decode(Setting::get(self::KEY), true);
        $saved = is_array($saved) ? $saved : [];

        $categories = [];

        foreach ([self::ALL, ...ProductRequest::CATEGORIES] as $category) {
            $row = $saved['categories'][$category] ?? [];

            $categories[$category] = [
                'to'      => (string) ($row['to'] ?? ''),
                'cc'      => (string) ($row['cc'] ?? ''),
                'subject' => (string) ($row['subject'] ?? ''),
                'body'    => (string) ($row['body'] ?? ''),
            ];
        }

        return [
            'subject'    => filled($saved['subject'] ?? null) ? $saved['subject'] : self::DEFAULT_SUBJECT,
            'body'       => filled($saved['body'] ?? null) ? $saved['body'] : self::DEFAULT_BODY,
            'categories' => $categories,
        ];
    }

    /**
     * Validate and store. Returns an error message, or null when saved.
     *
     * @param  array<string, mixed>  $input
     */
    public static function save(array $input): ?string
    {
        $clean = [
            'subject'    => trim((string) ($input['subject'] ?? '')),
            'body'       => trim((string) ($input['body'] ?? '')),
            'categories' => [],
        ];

        foreach ([self::ALL, ...ProductRequest::CATEGORIES] as $category) {
            $row = $input['categories'][$category] ?? [];
            $label = $category === self::ALL ? 'Every category' : $category;
            $out = ['subject' => trim((string) ($row['subject'] ?? '')), 'body' => trim((string) ($row['body'] ?? ''))];

            foreach (['to', 'cc'] as $field) {
                $list = trim((string) ($row[$field] ?? ''));
                $addresses = ProductRequestItSupportMapping::addresses($list);

                if ($list !== '' && !$addresses) {
                    return "{$label}: one of the " . strtoupper($field) . ' addresses is not a valid email address.';
                }

                $out[$field] = $addresses ? implode(', ', $addresses) : '';
            }

            $clean['categories'][$category] = $out;
        }

        Setting::set(self::KEY, json_encode($clean));

        return null;
    }

    /**
     * What the drawer starts from for a shoot in this category.
     *
     * @return array{to: string, cc: string, subject: string, body: string}
     */
    public static function forCategory(?string $category, ?array $settings = null): array
    {
        $settings ??= self::load();
        $row = $settings['categories'][$category] ?? [];
        $all = $settings['categories'][self::ALL];

        return [
            'to'      => filled($row['to'] ?? null) ? $row['to'] : $all['to'],
            'cc'      => self::merge($all['cc'], $row['cc'] ?? ''),
            'subject' => filled($row['subject'] ?? null) ? $row['subject'] : (filled($all['subject']) ? $all['subject'] : $settings['subject']),
            'body'    => filled($row['body'] ?? null) ? $row['body'] : (filled($all['body']) ? $all['body'] : $settings['body']),
        ];
    }

    /** Two comma lists as one, without repeats. */
    public static function merge(string ...$lists): string
    {
        return implode(', ', array_values(array_unique(array_filter(
            preg_split('/[\s,;]+/', implode(',', $lists)),
        ))));
    }
}

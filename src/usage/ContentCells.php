<?php

namespace BisonDigital\Variflow\Craft\usage;

/**
 * Reads Variflow values out of Craft 5's element content: `elements_sites.content` is a JSON
 * object keyed by field layout element UID. Pure, so it's tested without Craft.
 */
final class ContentCells
{
    /**
     * @param string|array<string, mixed>|null $content    the content column (JSON) or its decoded value
     * @param array<string, int>               $fieldsByUid Variflow layout element UID => field ID
     * @return list<array{uid: string, fieldId: int, value: string}> one per Variflow field present, empty values included
     */
    public static function decode(string|array|null $content, array $fieldsByUid): array
    {
        if (is_string($content)) {
            $content = $content === '' ? null : json_decode($content, true);
        }
        if (! is_array($content) || $fieldsByUid === []) {
            return [];
        }
        $out = [];
        foreach ($fieldsByUid as $uid => $fieldId) {
            if (! array_key_exists($uid, $content)) {
                continue;
            }
            $value = $content[$uid];
            $out[] = ['uid' => (string) $uid, 'fieldId' => $fieldId, 'value' => is_string($value) ? trim($value) : ''];
        }

        return $out;
    }
}

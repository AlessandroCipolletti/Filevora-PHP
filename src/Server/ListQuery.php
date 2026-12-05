<?php

declare(strict_types=1);

namespace Filevora\Server;

/** Shared list and search filters. Invalid values throw LIST_QUERY_INVALID. */
final class ListQuery
{
    /** @param array<string, mixed> $query @return array<string, mixed> */
    public static function parse(array $query): array
    {
        $types = self::strings($query['type'] ?? ($query['types'] ?? null));
        foreach ($types as $type) {
            if (!in_array($type, ['image', 'video', 'document', 'audio', 'text'], true)) {
                throw \Filevora\fail('LIST_QUERY_INVALID', ['message' => 'type must be image, video, document, audio, or text.']);
            }
        }
        $limit = self::int($query['limit'] ?? 20, 'limit', 1, 100) ?? 20;
        $sort = (string) ($query['sort'] ?? 'created');
        if (!in_array($sort, ['created', 'updated', 'size', 'filename'], true)) {
            throw \Filevora\fail('LIST_QUERY_INVALID', ['message' => 'sort must be created, updated, size, or filename.']);
        }
        $order = (string) ($query['order'] ?? 'desc');
        if (!in_array($order, ['asc', 'desc'], true)) {
            throw \Filevora\fail('LIST_QUERY_INVALID', ['message' => 'order must be asc or desc.']);
        }
        $visibility = $query['visibility'] ?? null;
        if ($visibility !== null && !in_array($visibility, ['public', 'private'], true)) {
            throw \Filevora\fail('LIST_QUERY_INVALID', ['message' => 'visibility must be public or private.']);
        }
        $description = $query['descriptionStatus'] ?? null;
        if ($description !== null && !in_array($description, ['pending', 'done', 'failed'], true)) {
            throw \Filevora\fail('LIST_QUERY_INVALID', ['message' => 'descriptionStatus must be pending, done, or failed.']);
        }
        $has = null;
        if (array_key_exists('hasDescription', $query) && $query['hasDescription'] !== null && $query['hasDescription'] !== '') {
            $raw = $query['hasDescription'];
            if (is_bool($raw)) {
                $has = $raw;
            } elseif ($raw === 'true' || $raw === '1') {
                $has = true;
            } elseif ($raw === 'false' || $raw === '0') {
                $has = false;
            } else {
                throw \Filevora\fail('LIST_QUERY_INVALID', ['message' => 'hasDescription must be true or false.']);
            }
        }

        return [
            'type' => $types,
            'limit' => $limit,
            'sort' => $sort,
            'order' => $order,
            'visibility' => $visibility,
            'preset' => self::text($query['preset'] ?? null),
            'status' => self::text($query['status'] ?? ($query['processingStatus'] ?? null)),
            'filename' => self::text($query['filename'] ?? null),
            'mime' => self::text($query['mime'] ?? null),
            'q' => self::text($query['q'] ?? null),
            'sizeMin' => self::int($query['sizeMin'] ?? null, 'sizeMin', 0, PHP_INT_MAX),
            'sizeMax' => self::int($query['sizeMax'] ?? null, 'sizeMax', 0, PHP_INT_MAX),
            'tags' => self::strings($query['tags'] ?? ($query['tag'] ?? null)),
            'tagsAll' => self::strings($query['tagsAll'] ?? null),
            'tagCategory' => self::text($query['tagCategory'] ?? null),
            'descriptionStatus' => $description,
            'hasDescription' => $has,
            'favorited' => self::flag($query, 'favorited') ?? false,
            'includeHidden' => self::flag($query, 'includeHidden') ?? false,
            'cursor' => self::text($query['cursor'] ?? null),
            'createdFrom' => self::text($query['createdFrom'] ?? ($query['createdAfter'] ?? null)),
            'createdTo' => self::text($query['createdTo'] ?? null),
            'updatedFrom' => self::text($query['updatedFrom'] ?? null),
            'updatedTo' => self::text($query['updatedTo'] ?? null),
            'durationMin' => self::int($query['durationMin'] ?? null, 'durationMin', 0, PHP_INT_MAX),
            'durationMax' => self::int($query['durationMax'] ?? null, 'durationMax', 0, PHP_INT_MAX),
            'widthMin' => self::int($query['widthMin'] ?? null, 'widthMin', 0, PHP_INT_MAX),
            'heightMin' => self::int($query['heightMin'] ?? null, 'heightMin', 0, PHP_INT_MAX),
        ];
    }

    /** @return list<string> */
    private static function strings(mixed $value): array
    {
        if ($value === null || $value === '') {
            return [];
        }
        $items = is_array($value) ? $value : explode(',', (string) $value);
        $out = [];
        foreach ($items as $item) {
            $item = trim((string) $item);
            if ($item !== '') {
                $out[] = $item;
            }
        }

        return $out;
    }

    /** @param array<string, mixed> $query */
    private static function flag(array $query, string $key): ?bool
    {
        if (!array_key_exists($key, $query) || $query[$key] === null || $query[$key] === '') {
            return null;
        }
        $raw = $query[$key];
        if (is_bool($raw)) {
            return $raw;
        }
        if ($raw === 'true' || $raw === '1' || $raw === 1) {
            return true;
        }
        if ($raw === 'false' || $raw === '0' || $raw === 0) {
            return false;
        }
        throw \Filevora\fail('LIST_QUERY_INVALID', ['message' => $key . ' must be true or false.']);
    }

    private static function text(mixed $value): ?string
    {
        if ($value === null || $value === '') {
            return null;
        }

        return (string) $value;
    }

    private static function int(mixed $value, string $name, int $min, int $max): ?int
    {
        if ($value === null || $value === '') {
            return null;
        }
        if (is_string($value) && !preg_match('/^\d+$/', $value)) {
            throw \Filevora\fail('LIST_QUERY_INVALID', ['message' => $name . ' must be an integer.']);
        }
        if (!is_numeric($value)) {
            throw \Filevora\fail('LIST_QUERY_INVALID', ['message' => $name . ' must be an integer.']);
        }
        $number = (int) $value;
        if ($number < $min || $number > $max) {
            throw \Filevora\fail('LIST_QUERY_INVALID', ['message' => $name . ' is outside the allowed range.']);
        }

        return $number;
    }
}

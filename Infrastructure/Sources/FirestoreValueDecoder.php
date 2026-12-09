<?php

declare(strict_types=1);

namespace Plugins\Import\Infrastructure\Sources;

use Plugins\Import\Application\Ports\DocumentDecoder;

/**
 * Firestore's typed REST values → plain PHP.
 *
 * Every Firestore value NAMES its own type (`integerValue`, `mapValue`, …), so
 * decoding is exact and needs no inference of any kind — which is the answer to
 * "how do you read a schemaless store without guessing a schema": you do not
 * guess; the wire format already said.
 *
 * Appwrite's importer flattens a map to `json_encode($mapValue)` — the typed
 * wire form, not the data — and stringifies a geopoint the same way. Here a map
 * is a map.
 *
 * ────────────────────────────────────────────────────────────────────────────
 * Known losses, stated here and in the README rather than discovered later
 * ────────────────────────────────────────────────────────────────────────────
 *  - Firestore timestamps carry NANOSECONDS; a PHP DateTimeImmutable carries
 *    microseconds, and MongoDB milliseconds. The tail is truncated.
 *  - `bytesValue` cannot travel through DocumentStorePort as bytes. By default
 *    it is REFUSED (the record fails, with the field named); with
 *    `$bytesAsBase64` it is carried as its base64 string — a deliberate change
 *    of type the operator opted into.
 *  - A `referenceValue` becomes its path string; the link is not re-created.
 */
final readonly class FirestoreValueDecoder implements DocumentDecoder
{
    public function __construct(private bool $bytesAsBase64 = false) {}

    /**
     * @param array<string,array<string,mixed>> $fields
     * @return array<string,mixed>
     *
     * @throws UnrepresentableValue
     */
    public function fields(array $fields, string $path = ''): array
    {
        $out = [];

        foreach ($fields as $name => $value) {
            $here       = $path === '' ? (string) $name : $path . '.' . $name;
            $out[$name] = $this->value(\is_array($value) ? $value : [], $here);
        }

        return $out;
    }

    /** @param array<string,mixed> $value */
    public function value(array $value, string $path): mixed
    {
        if (\array_key_exists('nullValue', $value)) {
            return null;
        }

        if (\array_key_exists('booleanValue', $value)) {
            return (bool) $value['booleanValue'];
        }

        if (\array_key_exists('integerValue', $value)) {
            return (int) $value['integerValue'];
        }

        if (\array_key_exists('doubleValue', $value)) {
            $d = $value['doubleValue'];

            // NaN and Infinity arrive as the strings "NaN" / "Infinity".
            return \is_string($d) ? match ($d) {
                'NaN'       => \NAN,
                'Infinity'  => \INF,
                '-Infinity' => -\INF,
                default     => (float) $d,
            } : (float) $d;
        }

        if (\array_key_exists('stringValue', $value)) {
            return (string) $value['stringValue'];
        }

        if (\array_key_exists('timestampValue', $value)) {
            try {
                return (new \DateTimeImmutable((string) $value['timestampValue']))
                    ->setTimezone(new \DateTimeZone('UTC'));
            } catch (\Exception) {
                throw new UnrepresentableValue("Field \"{$path}\" holds a timestamp that cannot be parsed.");
            }
        }

        if (\array_key_exists('bytesValue', $value)) {
            if (!$this->bytesAsBase64) {
                throw new UnrepresentableValue(\sprintf(
                    'Field "%s" holds bytes, which cannot be carried through DocumentStorePort or SQL as '
                    . 'bytes. Re-run with --bytes=base64 to carry it as a base64 string, or exclude the field.',
                    $path,
                ));
            }

            return (string) $value['bytesValue'];
        }

        if (\array_key_exists('referenceValue', $value)) {
            return (string) $value['referenceValue'];
        }

        if (\array_key_exists('geoPointValue', $value)) {
            $p = \is_array($value['geoPointValue']) ? $value['geoPointValue'] : [];

            // Either coordinate is OMITTED from the wire form when it is zero.
            return ['latitude' => (float) ($p['latitude'] ?? 0.0), 'longitude' => (float) ($p['longitude'] ?? 0.0)];
        }

        if (\array_key_exists('arrayValue', $value)) {
            $items = \is_array($value['arrayValue']) ? ($value['arrayValue']['values'] ?? []) : [];
            $out   = [];

            foreach ((array) $items as $i => $item) {
                $out[] = $this->value(\is_array($item) ? $item : [], $path . '[' . $i . ']');
            }

            return $out;
        }

        if (\array_key_exists('mapValue', $value)) {
            // An EMPTY map has no `fields` key at all.
            $fields = \is_array($value['mapValue']) ? ($value['mapValue']['fields'] ?? []) : [];

            return $this->fields(\is_array($fields) ? $fields : [], $path);
        }

        throw new UnrepresentableValue(\sprintf(
            'Field "%s" holds a Firestore value type this importer does not know (keys: %s). It is '
            . 'refused rather than skipped, because a skipped field is data that is gone.',
            $path === '' ? '(root)' : $path,
            implode(', ', \array_slice(array_keys($value), 0, 5)),
        ));
    }
}

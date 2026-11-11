<?php

declare(strict_types=1);

namespace Plugins\Import\Domain;

/**
 * The types a DECLARED schema may use, and what each one accepts.
 *
 * Every conversion here is strict and total: a value either fits the declared
 * type exactly or {@see SchemaViolation} is thrown naming it. There is no
 * "close enough", and nothing is ever guessed from neighbouring rows — that is
 * the point of requiring a schema at all.
 */
enum ColumnType: string
{
    case String   = 'string';
    case Int      = 'int';
    case Float    = 'float';
    case Bool     = 'bool';
    /** Decoded structure (map/list). Stored as JSON text by SQL destinations. */
    case Json     = 'json';
    /** An instant. Native form is DateTimeImmutable in UTC. */
    case DateTime = 'datetime';
    /** An exact decimal, carried as its digit string — never through a float. */
    case Decimal  = 'decimal';

    /** @throws SchemaViolation */
    public function coerce(mixed $value, string $field): mixed
    {
        return match ($this) {
            self::String   => $this->asString($value, $field),
            self::Int      => $this->asInt($value, $field),
            self::Float    => $this->asFloat($value, $field),
            self::Bool     => $this->asBool($value, $field),
            self::Json     => $this->asJson($value, $field),
            self::DateTime => $this->asDateTime($value, $field),
            self::Decimal  => $this->asDecimal($value, $field),
        };
    }

    /** The scalar a SQL driver binds for an already-coerced native value. */
    public function bind(mixed $native): string|int|float|bool|null
    {
        if ($native === null) {
            return null;
        }

        return match ($this) {
            self::Json     => json_encode($native, \JSON_THROW_ON_ERROR | \JSON_UNESCAPED_UNICODE | \JSON_UNESCAPED_SLASHES),
            self::DateTime => $native instanceof \DateTimeInterface
                ? \DateTimeImmutable::createFromInterface($native)->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d H:i:s.u')
                : (string) $native,
            default        => $native,
        };
    }

    private function asString(mixed $v, string $f): string
    {
        return match (true) {
            \is_string($v)                  => $v,
            \is_int($v), \is_float($v)      => (string) $v,
            default                         => throw $this->bad($f, $v),
        };
    }

    private function asInt(mixed $v, string $f): int
    {
        if (\is_int($v)) {
            return $v;
        }

        if (\is_string($v) && preg_match('/^-?\d{1,19}$/', $v) === 1) {
            $i = (int) $v;

            if ((string) $i === $v) {
                return $i;
            }

            // "-0", "007", or a value past PHP_INT_MAX that (int) saturated:
            // digits only, but not the canonical text of the int they parse
            // to. Accepting them would make 007 and 7 the same key.
            throw $this->bad($f, $v, 'not a canonical integer');
        }

        if (\is_float($v) && is_finite($v) && floor($v) === $v && abs($v) < 9.0e18) {
            return (int) $v;
        }

        throw $this->bad($f, $v);
    }

    private function asFloat(mixed $v, string $f): float
    {
        if (\is_float($v) || \is_int($v)) {
            return (float) $v;
        }

        if (\is_string($v) && is_numeric($v) && trim($v) === $v) {
            return (float) $v;
        }

        throw $this->bad($f, $v);
    }

    private function asBool(mixed $v, string $f): bool
    {
        if (\is_bool($v)) {
            return $v;
        }

        $token = \is_string($v) ? strtolower($v) : $v;

        return match ($token) {
            1, '1', 'true', 't'  => true,
            0, '0', 'false', 'f' => false,
            default              => throw $this->bad($f, $v),
        };
    }

    private function asJson(mixed $v, string $f): mixed
    {
        if (\is_string($v)) {
            try {
                return json_decode($v, true, 512, \JSON_THROW_ON_ERROR);
            } catch (\JsonException) {
                throw $this->bad($f, $v, 'not valid JSON');
            }
        }

        if (\is_array($v) || \is_scalar($v)) {
            return $v;
        }

        throw $this->bad($f, $v);
    }

    private function asDateTime(mixed $v, string $f): \DateTimeImmutable
    {
        if ($v instanceof \DateTimeInterface) {
            return \DateTimeImmutable::createFromInterface($v)->setTimezone(new \DateTimeZone('UTC'));
        }

        // PHP's own parser accepts "tomorrow" and "last monday", which in an
        // import is a typo being turned into a date. Only an explicit
        // ISO-8601 shape is read.
        if (
            \is_string($v)
            && preg_match(
                '/^\d{4}-\d{2}-\d{2}(?:[T ]\d{2}:\d{2}(?::\d{2}(?:\.\d{1,9})?)?)?(?:Z|[+-]\d{2}(?::?\d{2})?)?$/',
                $v,
            ) === 1
        ) {
            try {
                return (new \DateTimeImmutable($v, new \DateTimeZone('UTC')))->setTimezone(new \DateTimeZone('UTC'));
            } catch (\Exception) {
                throw $this->bad($f, $v, 'not a real date');
            }
        }

        throw $this->bad($f, $v, 'expected an ISO-8601 date or datetime');
    }

    private function asDecimal(mixed $v, string $f): string
    {
        if (\is_int($v)) {
            return (string) $v;
        }

        // A float is refused: the value has already been through binary
        // floating point, so "0.1" arrives as 0.1000000000000000055…, and an
        // exact-decimal column fed from it is exact only in name.
        if (\is_string($v) && preg_match('/^-?\d+(?:\.\d+)?$/', $v) === 1) {
            return $v;
        }

        throw $this->bad($f, $v, \is_float($v) ? 'a float cannot carry an exact decimal' : '');
    }

    private function bad(string $field, mixed $value, string $why = ''): SchemaViolation
    {
        return new SchemaViolation(\sprintf(
            'Field "%s" is declared %s but holds %s%s.',
            $field,
            $this->value,
            get_debug_type($value) . (\is_scalar($value) ? ' ' . self::preview((string) $value) : ''),
            $why === '' ? '' : " ({$why})",
        ));
    }

    private static function preview(string $v): string
    {
        $safe = preg_replace('/[^\x20-\x7E]/', '?', $v) ?? '';

        return '"' . (\strlen($safe) > 40 ? substr($safe, 0, 37) . '...' : $safe) . '"';
    }
}

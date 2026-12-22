<?php

namespace IsmailElbery\MigrationDataCheck\Data;

/**
 * Integer column sizes and their ranges. Bounds are strings: the unsigned
 * BIGINT maximum does not fit in a PHP int.
 */
enum IntegerType: string
{
    case Tiny = 'tinyint';
    case Small = 'smallint';
    case Medium = 'mediumint';
    case Regular = 'int';
    case Big = 'bigint';

    private const BLUEPRINT = [
        'tinyInteger' => [self::Tiny, false], 'unsignedTinyInteger' => [self::Tiny, true],
        'smallInteger' => [self::Small, false], 'unsignedSmallInteger' => [self::Small, true],
        'mediumInteger' => [self::Medium, false], 'unsignedMediumInteger' => [self::Medium, true],
        'integer' => [self::Regular, false], 'unsignedInteger' => [self::Regular, true],
        'bigInteger' => [self::Big, false], 'unsignedBigInteger' => [self::Big, true],
    ];

    /** @return array{0: self, 1: bool}|null  the size and whether the method itself is unsigned */
    public static function fromBlueprint(string $method): ?array
    {
        return self::BLUEPRINT[$method] ?? null;
    }

    /** @return list<string> */
    public static function blueprintMethods(): array
    {
        return array_keys(self::BLUEPRINT);
    }

    public static function fromDataType(string $dataType): ?self
    {
        return self::tryFrom(strtolower($dataType));
    }

    public function bits(): int
    {
        return match ($this) {
            self::Tiny => 8,
            self::Small => 16,
            self::Medium => 24,
            self::Regular => 32,
            self::Big => 64,
        };
    }

    /** @return array{0: string, 1: string} */
    public function range(bool $unsigned): array
    {
        return match ($this) {
            self::Tiny => $unsigned ? ['0', '255'] : ['-128', '127'],
            self::Small => $unsigned ? ['0', '65535'] : ['-32768', '32767'],
            self::Medium => $unsigned ? ['0', '16777215'] : ['-8388608', '8388607'],
            self::Regular => $unsigned ? ['0', '4294967295'] : ['-2147483648', '2147483647'],
            self::Big => $unsigned ? ['0', '18446744073709551615'] : ['-9223372036854775808', '9223372036854775807'],
        };
    }

    /** True when every value of (from, fromUnsigned) fits in (this, unsigned). */
    public function contains(self $from, bool $fromUnsigned, bool $unsigned): bool
    {
        if ($unsigned) {
            return $fromUnsigned && $from->bits() <= $this->bits();
        }

        return $fromUnsigned ? $from->bits() < $this->bits() : $from->bits() <= $this->bits();
    }
}

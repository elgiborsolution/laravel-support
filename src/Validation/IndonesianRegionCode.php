<?php

namespace ElgiborSolution\Support\Validation;

use Closure;
use Illuminate\Contracts\Validation\DataAwareRule;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Support\Arr;
use Illuminate\Support\Str;
use InvalidArgumentException;

/**
 * An official Indonesian region code (Kemendagri, dotted, as in @elgiborsolution/indonesian-regions):
 * province 32, city 32.73, district 32.73.01, subdistrict (kelurahan/desa) 32.73.01.1002.
 * With $parent (dot path of another request field; each * takes the attribute's segment at that position, e.g.
 * 'items.*.district' for 'items.2.village') the code must lie inside that field's code when it is filled.
 * Format only: whether the code exists in the dataset is not checked.
 */
final class IndonesianRegionCode implements DataAwareRule, ValidationRule
{
    public const PROVINCE = 'province';

    public const CITY = 'city';

    public const DISTRICT = 'district';

    public const SUBDISTRICT = 'subdistrict';

    private const PATTERNS = [
        self::PROVINCE => ['/^[0-9]{2}\z/', '32'],
        self::CITY => ['/^[0-9]{2}\.[0-9]{2}\z/', '32.73'],
        self::DISTRICT => ['/^[0-9]{2}\.[0-9]{2}\.[0-9]{2}\z/', '32.73.01'],
        self::SUBDISTRICT => ['/^[0-9]{2}\.[0-9]{2}\.[0-9]{2}\.[0-9]{4}\z/', '32.73.01.1002'],
    ];

    /** @var array<string, mixed> */
    private array $data = [];

    public function __construct(private readonly string $level = self::SUBDISTRICT, private readonly ?string $parent = null)
    {
        if (! isset(self::PATTERNS[$level])) {
            throw new InvalidArgumentException("Unknown region level [$level]: use province, city, district or subdistrict.");
        }
    }

    /** @param array<string, mixed> $data */
    public function setData(array $data): static
    {
        $this->data = $data;

        return $this;
    }

    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        [$pattern, $example] = self::PATTERNS[$this->level];
        if (! is_string($value) || ! preg_match($pattern, $value)) {
            $fail("The :attribute must be an Indonesian {$this->level} code like $example.");

            return;
        }
        $parent = $this->parent === null ? null : Arr::get($this->data, $this->parentPath($attribute));
        $parent = is_int($parent) ? (string) $parent : $parent; // JSON number, e.g. province 32
        if (is_string($parent) && $parent !== '' && ! str_starts_with($value, $parent.'.')) {
            $fail('The :attribute is not inside the selected '.str_replace('_', ' ', (string) Str::afterLast((string) $this->parent, '.')).'.');
        }
    }

    /** 'items.*.district' for attribute 'items.2.village' -> 'items.2.district' (each * takes the attribute's segment there). */
    private function parentPath(string $attribute): string
    {
        $segments = explode('.', $attribute);
        $path = explode('.', (string) $this->parent);
        foreach ($path as $i => $segment) {
            if ($segment === '*') {
                $path[$i] = $segments[$i] ?? $segment;
            }
        }

        return implode('.', $path);
    }
}

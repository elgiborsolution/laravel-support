<?php

namespace ElgiborSolution\Support\Tests;

use ElgiborSolution\Support\Validation\IndonesianRegionCode;
use Illuminate\Support\Facades\Validator;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;

class IndonesianRegionCodeTest extends TestCase
{
    private function passes(mixed $value, string $level): bool
    {
        return Validator::make(['code' => $value], ['code' => [new IndonesianRegionCode($level)]])->passes();
    }

    public static function codes(): array
    {
        // Codes from @elgiborsolution/indonesian-regions (Kepmendagri 300.2.2-2138/2025): 32 Jawa Barat, 32.73 Kota Bandung.
        return [
            'province' => ['province', '32', ['3', '320', '32.', ' 32', '32 ', 'ab', '３２', "32\n"]],
            'city' => ['city', '32.73', ['32', '32.7', '32.730', '3273', '32-73', '32.73.01']],
            'district' => ['district', '32.73.01', ['32.73', '32.73.1', '32.73.001', '32.73.01.1002']],
            'subdistrict' => ['subdistrict', '32.73.01.1002', ['32.73.01', '32.73.01.102', '32.73.01.10021', '32.73.01.100a', '11.01.01.2001.']],
        ];
    }

    #[DataProvider('codes')]
    public function test_format_per_level(string $level, string $valid, array $invalid): void
    {
        $this->assertTrue($this->passes($valid, $level), $valid);
        foreach ($invalid as $code) {
            $this->assertFalse($this->passes($code, $level), "[$code] accepted as $level");
        }
    }

    public function test_non_strings_fail_and_absent_values_are_left_to_required(): void
    {
        $this->assertFalse($this->passes(32, 'province'));
        $this->assertFalse($this->passes(['32'], 'province'));
        $this->assertTrue(Validator::make([], ['code' => [new IndonesianRegionCode('province')]])->passes());
        $this->assertTrue(Validator::make(['code' => null], ['code' => ['nullable', new IndonesianRegionCode('province')]])->passes());
    }

    public function test_the_default_level_is_subdistrict(): void
    {
        $this->assertTrue(Validator::make(['v' => '32.73.01.1002'], ['v' => [new IndonesianRegionCode]])->passes());
        $this->assertFalse(Validator::make(['v' => '32.73.01'], ['v' => [new IndonesianRegionCode]])->passes());
    }

    public function test_parent_consistency_when_several_levels_are_submitted(): void
    {
        $rules = [
            'province' => ['required', new IndonesianRegionCode('province')],
            'city' => ['required', new IndonesianRegionCode('city', parent: 'province')],
            'district' => ['required', new IndonesianRegionCode('district', parent: 'city')],
            'address.village' => ['required', new IndonesianRegionCode('subdistrict', parent: 'district')],
        ];
        $ok = ['province' => '32', 'city' => '32.73', 'district' => '32.73.01', 'address' => ['village' => '32.73.01.1002']];

        $this->assertTrue(Validator::make($ok, $rules)->passes());

        $v = Validator::make(['city' => '31.73'] + $ok, $rules);
        $this->assertFalse($v->passes());
        $this->assertSame(['city', 'district'], array_keys($v->errors()->toArray())); // the district is outside 31.73 too

        $v = Validator::make(['address' => ['village' => '32.71.01.1002']] + $ok, $rules);
        $this->assertSame(['address.village'], array_keys($v->errors()->toArray()));

        // "32.7" is a prefix of "32.73" as a string but not as a code: the parent must end at a dot.
        $this->assertFalse(Validator::make(['p' => '32.7', 'c' => '32.73'], ['c' => [new IndonesianRegionCode('city', parent: 'p')]])->passes());
    }

    public function test_an_absent_parent_is_not_checked_and_the_parent_may_be_any_ancestor(): void
    {
        $this->assertTrue(Validator::make(['village' => '32.73.01.1002'], ['village' => [new IndonesianRegionCode('subdistrict', parent: 'district')]])->passes());
        $this->assertTrue(Validator::make(['p' => '32', 'v' => '32.73.01.1002'], ['v' => [new IndonesianRegionCode('subdistrict', parent: 'p')]])->passes());
        $this->assertFalse(Validator::make(['p' => '33', 'v' => '32.73.01.1002'], ['v' => [new IndonesianRegionCode('subdistrict', parent: 'p')]])->passes());
    }

    public function test_a_wildcard_parent_uses_the_same_repeater_row(): void
    {
        $rules = ['addresses.*.village' => [new IndonesianRegionCode('subdistrict', parent: 'addresses.*.district')]];
        $data = ['addresses' => [
            ['district' => '32.73.01', 'village' => '32.73.01.1002'],
            ['district' => '32.73.02', 'village' => '32.73.01.1002'], // row 1: village outside its own district
        ]];

        $v = Validator::make($data, $rules);
        $this->assertSame(['addresses.1.village'], array_keys($v->errors()->toArray()));
        $this->assertStringContainsString('selected district', $v->errors()->first('addresses.1.village'));
    }

    public function test_an_integer_parent_is_compared_as_a_code(): void
    {
        $rules = ['city' => [new IndonesianRegionCode('city', parent: 'province')]];

        $this->assertTrue(Validator::make(['province' => 32, 'city' => '32.73'], $rules)->passes());
        $this->assertFalse(Validator::make(['province' => 33, 'city' => '32.73'], $rules)->passes());
    }

    public function test_the_message_names_the_attribute_and_level(): void
    {
        $v = Validator::make(['ktp_village' => 'x'], ['ktp_village' => [new IndonesianRegionCode('subdistrict')]]);
        $this->assertStringContainsString('ktp village', $v->errors()->first('ktp_village'));
        $this->assertStringContainsString('subdistrict', $v->errors()->first('ktp_village'));
    }

    public function test_an_unknown_level_throws(): void
    {
        $this->expectException(InvalidArgumentException::class);
        new IndonesianRegionCode('village');
    }
}

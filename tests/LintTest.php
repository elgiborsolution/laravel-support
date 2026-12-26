<?php

namespace ElgiborSolution\Support\Tests;

use ElgiborSolution\Support\Lint\Lint;
use PHPUnit\Framework\TestCase as PhpUnit;

class LintTest extends PhpUnit
{
    private function tmp(string $name, string $content): string
    {
        $dir = sys_get_temp_dir().'/esol-lint-'.getmypid();
        @mkdir($dir);
        file_put_contents($path = "{$dir}/{$name}", $content);

        return $path;
    }

    public function test_readme_headings_present_in_order(): void
    {
        $ok = $this->tmp('ok.md', "# x\n## Installation\n## Configuration\n## Routes\n## Permissions\n## Events\n## Testing\n## Upgrading\n## License\n");
        $this->assertSame([], Lint::readme($ok));

        $bad = $this->tmp('bad.md', "## Installation\n## Events\n## Configuration\n## 🧪 Testing\n## Upgrading\n");
        $problems = Lint::readme($bad);
        $this->assertContains("{$bad}: missing heading '## Permissions'", $problems);
        $this->assertContains("{$bad}: missing heading '## Testing'", $problems);
        $this->assertContains("{$bad}: '## Events' must come after '## Permissions'", $problems);
    }

    public function test_readme_ignores_code_fences_and_flags_duplicates(): void
    {
        $all = "## Installation\n## Configuration\n## Routes\n## Permissions\n## Events\n## Testing\n## Upgrading\n## License\n";
        $fenced = $this->tmp('fenced.md', "```md\n## Testing\n```\n~~~\n## License\n~~~\n".$all);
        $this->assertSame([], Lint::readme($fenced));

        $onlyInFence = $this->tmp('only-fence.md', str_replace("## Upgrading\n", "```\n## Upgrading\n```\n", $all));
        $this->assertContains("{$onlyInFence}: missing heading '## Upgrading'", Lint::readme($onlyInFence));

        $dup = $this->tmp('dup.md', $all."## Testing\n");
        $this->assertContains("{$dup}: '## Testing' appears 2 times", Lint::readme($dup));
    }

    public function test_money_lint_flags_float_math_only(): void
    {
        $file = $this->tmp('Money.php', <<<'PHP'
<?php
$a = (float) $amount;
$b = round($amount, 2);
$c = floatval($x);
function total(float $x): string {}
function rate(): ?float {}
$casts = ['amount' => 'float'];
$q = $request->float('amount');
$ok1 = Money::round($a);
$ok2 = $this->round($a);
public static function round(string $value): string {}
function input(int|float|string $qty): string {}
$ok3 = bcadd($a, $b, 2);
// (float) in a comment is fine
 * round( in a docblock is fine
$ms = round(microtime(true) * 1000); // money-lint: ignore timing only
PHP);

        $lines = array_map(fn ($p) => (int) explode(':', substr($p, strlen($file) + 1))[0], Lint::money([$file]));

        $this->assertSame([2, 3, 4, 5, 6, 7, 8], $lines);
        $this->assertSame(["nope: not found"], Lint::money(['nope']));
    }
}

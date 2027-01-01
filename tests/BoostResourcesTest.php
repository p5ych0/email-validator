<?php

declare(strict_types=1);

namespace P5ych0\EmailValidator\Tests;

use Illuminate\Filesystem\Filesystem;
use Illuminate\View\Compilers\BladeCompiler;
use PHPUnit\Framework\TestCase;

final class BoostResourcesTest extends TestCase
{
    private const string RESOURCES = __DIR__ . '/../resources/boost';
    private const string SKILL = 'p5ych0-email-validator';

    public function testGuidelinesCompileToStaticTextAndReferenceTheSkill(): void
    {
        $files = new Filesystem();
        $blade = new BladeCompiler($files, sys_get_temp_dir());
        $compiled = $blade->compileString($files->get(self::RESOURCES . '/guidelines/core.blade.php'));

        self::assertStringNotContainsString('<?', $compiled);
        self::assertStringContainsString(self::SKILL, $compiled);
        self::assertStringContainsString('safe_email', $compiled);
    }

    public function testSkillHasMatchingMetadataAndInstructions(): void
    {
        $skill = (new Filesystem())->get(self::RESOURCES . '/skills/' . self::SKILL . '/SKILL.md');
        self::assertSame(1, preg_match('/\A---\R(.*?)\R---\R(.+)\z/s', $skill, $parts));
        self::assertMatchesRegularExpression('/^name:\h+' . self::SKILL . '\h*\r?$/m', $parts[1]);
        self::assertMatchesRegularExpression('/^description:\h+\S/m', $parts[1]);
        self::assertStringContainsString('safe_email', $parts[2]);
    }
}

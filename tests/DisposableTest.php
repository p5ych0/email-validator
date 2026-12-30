<?php

declare(strict_types=1);

namespace P5ych0\EmailValidator\Tests;

use P5ych0\EmailValidator\Disposable\DisposableDomains;
use PHPUnit\Framework\TestCase;

final class DisposableTest extends TestCase
{
    public function testPublicListMatchesOnlyWholeLabels(): void
    {
        $domains = new DisposableDomains();
        foreach (['mailinator.com', 'mx.eu.mailinator.com', '10minutemail.com', 'yopmail.com', 'guerrillamail.com', 'temp-mail.org'] as $domain) {
            self::assertTrue($domains->contains($domain), $domain);
        }
        foreach (['gmail.com', 'googlemail.com', 'proton.me', 'example.org', 'xmailinator.com', 'mailinator.com.example.org'] as $domain) {
            self::assertFalse($domains->contains($domain), $domain);
        }
    }

    public function testExplicitOverridesUseTheClosestParentAndAWholeLabelBoundary(): void
    {
        $domains = new DisposableDomains(
            ['Blocked.ORG', 'deny.team.mailinator.com', 'пошта.ua', 'tied.net'],
            ['team.mailinator.com', 'TIED.NET']
        );
        self::assertTrue($domains->contains('news.blocked.org'));
        self::assertFalse($domains->contains('goodblocked.org'));
        self::assertTrue($domains->contains('xn--80a1acn3a.ua'));
        self::assertFalse($domains->contains('help.team.mailinator.com'));
        self::assertTrue($domains->contains('deny.team.mailinator.com'));
        self::assertTrue($domains->contains('other.mailinator.com'));
        self::assertFalse($domains->contains('tied.net'));
    }

    public function testLocalOverridesAreIsolatedBetweenValidators(): void
    {
        $one = new DisposableDomains(allowed: ['mailinator.com']);
        $two = new DisposableDomains();
        self::assertFalse($one->contains('mailinator.com'));
        self::assertTrue($two->contains('mailinator.com'));
    }
}

<?php

declare(strict_types=1);

namespace P5ych0\EmailValidator;

/** Names shared by the PHP API and Laravel's safe_email rule. */
enum Check: string
{
    case Syntax = 'syntax';
    case Tld = 'tld';
    case Spoof = 'spoof';
    case Disposable = 'disposable';
    case Dns = 'dns';
    case Smtp = 'smtp';
    case SmtpRecipient = 'smtp_recipient';
}

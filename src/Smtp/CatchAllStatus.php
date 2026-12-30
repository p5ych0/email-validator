<?php

declare(strict_types=1);

namespace P5ych0\EmailValidator\Smtp;

/** A domain-level observation, never proof that a specific mailbox exists. */
enum CatchAllStatus: string
{
    case Suspected = 'suspected';
    case NotDetected = 'not_detected';
    case Unknown = 'unknown';
}

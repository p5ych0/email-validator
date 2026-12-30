<?php

declare(strict_types=1);

namespace P5ych0\EmailValidator\Smtp;

/** Outcome of the RCPT command, independent of mailbox ownership. */
enum RecipientStatus: string
{
    case Accepted = 'accepted';
    case Rejected = 'rejected';
    case Unknown = 'unknown';
}

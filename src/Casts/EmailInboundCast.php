<?php

declare(strict_types=1);

namespace P5ych0\EmailValidator\Casts;

use Illuminate\Contracts\Database\Eloquent\CastsInboundAttributes;

final class EmailInboundCast implements CastsInboundAttributes
{
    use WritesEmail;
}

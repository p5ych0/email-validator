<?php

declare(strict_types=1);

return [
    'safe_email' => 'The :attribute field must be a valid email address.',
    'reasons' => [
        'invalid_address' => 'Enter a valid email address.',
        'invalid_domain' => 'Check the domain after the @ sign.',
        'unknown_tld' => 'Check the ending of the email domain.',
        'suspicious' => 'Check the email address for lookalike characters.',
        'disposable' => 'Please use a permanent email address.',
        'no_mail' => 'No mail server was found for this domain.',
        'null_mx' => 'This domain does not accept email.',
        'dns_temporary' => 'We could not check the email domain. Please try again later.',
        'smtp_unavailable' => 'We could not reach the mail server. Please try again later.',
        'smtp_no_public_route' => 'No public mail server is available for this domain.',
        'recipient_rejected' => 'The mail server rejected this recipient. Check the email address.',
    ],
];

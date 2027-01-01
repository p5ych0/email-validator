<?php

declare(strict_types=1);

namespace P5ych0\EmailValidator;

use InvalidArgumentException;

/** @internal Syntax and safe domain parsing always run. */
final readonly class CheckSet
{
    private function __construct(
        public bool $tld,
        public bool $spoof,
        public bool $disposable,
        public bool $dns,
        public bool $smtp,
        public bool $smtpRecipient,
    ) {
    }

    public static function fromConfig(#[\SensitiveParameter] array $config): self
    {
        $dns = $config['check_dns'] === true;
        $smtp = $dns && $config['check_smtp'] === true;

        return new self(
            $config['check_tld'],
            $config['check_spoof'],
            $config['check_disposable'],
            $dns,
            $smtp,
            $smtp && $config['check_smtp_recipient'] === true,
        );
    }

    /** @param list<Check|string>|null $checks */
    public function select(?array $checks): self
    {
        if ($checks === null) {
            return $this;
        }
        if (!array_is_list($checks)) {
            throw new InvalidArgumentException('Email checks must be a list of check names.');
        }

        $selected = [];
        foreach ($checks as $check) {
            if (is_string($check)) {
                $check = Check::tryFrom(strtolower(trim($check)));
            }
            if (!$check instanceof Check) {
                throw new InvalidArgumentException('Unknown email check. Choose from ' .
                    implode(', ', array_column(Check::cases(), 'value')) . '.');
            }
            $selected[$check->value] = true;
        }

        // Only include dependencies in one direction. DNS never opts into SMTP,
        // and a greeting check never opts into sending the recipient.
        $recipient = isset($selected[Check::SmtpRecipient->value]);
        $smtp = $recipient || isset($selected[Check::Smtp->value]);
        $dns = $smtp || isset($selected[Check::Dns->value]);

        if ($dns && !$this->dns) {
            throw new InvalidArgumentException('The selected checks require check_dns to be enabled.');
        }
        if ($smtp && !$this->smtp) {
            throw new InvalidArgumentException('The selected checks require check_smtp to be enabled.');
        }
        if ($recipient && !$this->smtpRecipient) {
            throw new InvalidArgumentException('The recipient check requires check_smtp_recipient to be enabled.');
        }

        return new self(
            isset($selected[Check::Tld->value]),
            isset($selected[Check::Spoof->value]),
            isset($selected[Check::Disposable->value]),
            $dns,
            $smtp,
            $recipient,
        );
    }
}

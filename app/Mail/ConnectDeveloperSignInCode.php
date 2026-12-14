<?php

namespace App\Mail;

use Illuminate\Mail\Mailable;

final class ConnectDeveloperSignInCode extends Mailable
{
    public function __construct(public readonly string $workspaceId, public readonly string $oneTimeCode) {}

    public function build(): self
    {
        return $this->subject('Your sandbox developer workspace sign-in code')->text('connect-developer.vendor-email');
    }
}

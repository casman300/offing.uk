<?php

namespace App\Mail;

use Illuminate\Bus\Queueable;
use Illuminate\Mail\Mailable;
use Illuminate\Queue\SerializesModels;

/**
 * Someone offered to share their calendar (spec §7/§22). Sent only to an
 * account — only an account can answer — and it carries no token: the
 * offer is answered from the signed-in Sharing page.
 */
class ShareOfferedMail extends Mailable
{
    use Queueable, SerializesModels;

    public function __construct(
        public string $offeredBy,
        public string $level,
        public string $url,
    ) {}

    public function build(): self
    {
        return $this
            ->subject("{$this->offeredBy} wants to share their calendar with you on Offing")
            ->markdown('emails.share-offered');
    }
}

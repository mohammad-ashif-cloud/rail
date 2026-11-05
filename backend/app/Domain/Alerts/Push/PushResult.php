<?php

namespace App\Domain\Alerts\Push;

enum PushResult: string
{
    case Sent = 'sent';
    /** The push service says the subscription is gone (404/410): it must be deleted. */
    case Expired = 'expired';
    case Failed = 'failed';
}

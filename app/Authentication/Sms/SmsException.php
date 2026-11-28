<?php

namespace App\Authentication\Sms;

use RuntimeException;

// The SMS provider could not be reached or refused the message. The message is for logs only.
class SmsException extends RuntimeException {}

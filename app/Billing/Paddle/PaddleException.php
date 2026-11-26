<?php

namespace App\Billing\Paddle;

use RuntimeException;

// Paddle's API could not be reached or refused a request. The message is safe to show to users; Paddle's own
// error detail is only logged.
class PaddleException extends RuntimeException {}

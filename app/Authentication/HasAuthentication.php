<?php

namespace App\Authentication;

use App\Authentication\Notifications\ResetPassword;

// For the user model: Laravel's password broker sends the module's reset email (config authentication.urls.reset_password).
trait HasAuthentication
{
    public function sendPasswordResetNotification(#[\SensitiveParameter] $token): void
    {
        $this->notify(new ResetPassword($token));
    }
}

<?php

namespace Tests;

use App\Models\User;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Foundation\Testing\TestCase as BaseTestCase;

abstract class TestCase extends BaseTestCase
{
    public function be(Authenticatable $user, $guard = null)
    {
        parent::be($user, $guard);

        // Authenticated operator fixtures represent a completed Admin Sudin login.
        if ($user instanceof User && $user->requiresAdminSso()) {
            $this->withSession(['admin_sso_user_id' => $user->id]);
        } else {
            $this->app['session']->forget('admin_sso_user_id');
        }

        return $this;
    }
}

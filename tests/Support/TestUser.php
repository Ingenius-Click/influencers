<?php

namespace Ingenius\Influencers\Tests\Support;

use Illuminate\Foundation\Auth\User;

class TestUser extends User
{
    protected $guarded = [];

    public array $permissions = [];

    public function can($abilities, $arguments = []): bool
    {
        return in_array($abilities, $this->permissions, true);
    }
}

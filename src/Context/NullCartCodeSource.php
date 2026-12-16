<?php

namespace Ingenius\Influencers\Context;

class NullCartCodeSource implements CartCodeSource
{
    public function currentCode(): ?string
    {
        return null;
    }
}

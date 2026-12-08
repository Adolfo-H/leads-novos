<?php

namespace App\Console\Concerns;

trait ReadsStringCommandInput
{
    protected function stringArgument(string $name): string
    {
        $value = $this->argument($name);

        return is_scalar($value) ? (string) $value : '';
    }

    protected function stringOption(string $name): string
    {
        $value = $this->option($name);

        return is_scalar($value) ? (string) $value : '';
    }
}

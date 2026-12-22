<?php

namespace App\Support\Ssh;

use App\Support\OneWordCommand;

/**
 * Every command SSHhh runs is sent as a single word, so Windows servers with Git Bash as
 * their SSH shell run all of it, not just the first word (see OneWordCommand).
 */
trait SendsOneWordCommands
{
    /**
     * @param  string  $command
     * @param  callable|null  $callback
     * @return string|bool
     */
    public function exec($command, $callback = null)
    {
        return parent::exec(OneWordCommand::wrap((string) $command), $callback);
    }
}

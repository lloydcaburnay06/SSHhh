<?php

namespace App\Support\Ssh;

use phpseclib3\Net\SSH2;

/** An SSH connection that sends every command as one word. */
class Connection extends SSH2
{
    use SendsOneWordCommands;
}

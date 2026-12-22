<?php

namespace App\Support\Ssh;

use phpseclib3\Net\SFTP;

/** An SFTP connection (file manager) whose commands are also sent as one word. */
class FileConnection extends SFTP
{
    use SendsOneWordCommands;
}

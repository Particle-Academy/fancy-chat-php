<?php

declare(strict_types=1);

function terminalApproval(): array
{
    return ['approvalId' => 'terminal-ap', 'title' => 'Apply?', 'stagedWrite' => 'terminal-write', 'options' => [['id' => 'yes', 'label' => 'Yes', 'kind' => 'allow-once']]];
}

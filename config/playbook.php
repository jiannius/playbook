<?php

return [
    'agents' => [
        'enabled' => true,  // false: render nothing, remove the managed directories, check nothing (the push block has no opt-out)
        'except' => [],     // agent names to opt out of, e.g. ['data-import']
    ],
];

<?php

return [
    'nav' => [
        'workspace' => 'Runs',
        'files' => 'File explorer',
        'changes' => 'Changes',
        'git' => 'Git',
        'pull-requests' => 'Pull requests',
        'settings' => 'Settings',
    ],
    'runs_description' => 'Start a QA run and review the results for this project.',
    'generate_guidance' => 'Generate prompt',
    'guidance_intro' => 'Prioritize these rules where they apply to the selected scope. Record expected behavior, observed behavior, and evidence for any confirmed issue.',
    'guidance_site' => 'Use the available browser evidence. List checks or user journeys that still need manual review.',
    'guidance_code' => 'Trace confirmed issues to the relevant source and tests. Propose the smallest fix and a regression test. Identify any checks that still need review.',
];

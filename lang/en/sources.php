<?php

declare(strict_types=1);

return [
    'move_syncing' => 'Wait for the current sync to finish, then move the source.',
    'move_in_progress' => 'Wait for the current source move to finish.',
    'move_queued' => 'Source move queued. Its content stays in the current scope until the move finishes.',
    'move_failed' => 'The move failed. The source remains in its current scope. Review the reason, then retry the move to the same destination.',
    'move_stalled' => 'The move is waiting for its worker to recover. The source remains in its current scope.',
    'move_retry_destination' => 'Retry the failed move with its original destination.',
    'move_scope_changed' => 'The source scope changed. Reopen its settings to review and try again.',
    'moved' => 'Source moved.',
    'added_to_destination' => 'Source added to the selected destination. Its first sync was queued.',
    'credential_required' => 'This repository needs a Git credential: choose one or add one.',
    'credential_required_named' => 'This repository needs a Git credential: choose :name or add one.',
    'invalid_branch' => 'Choose a branch or tag that exists in this repository.',
    'invalid_folder' => 'Choose a folder that exists in this branch.',
    'invalid_local_folder' => 'Choose a folder inside an approved import location.',
    'wrong_source_type' => 'Choose the source type that matches this Git host.',
    'check_again' => 'Check access again to continue.',
    'fine_grained_token' => 'Paste a GitHub fine-grained token with read access to repository contents.',
    'approved_repository_link' => 'Enter the HTTPS or SSH link to an approved Git repository.',
    'share_company_only' => 'Sharing is available for company-level sources.',
];

<?php

declare(strict_types=1);

use App\Services\LessonRuleConflictService;

/** @return list<array{item: string, statement: string, citation: array<string, mixed>}> */
function conflictRules(string ...$statements): array
{
    return array_map(static fn (string $statement): array => ['item' => md5($statement), 'statement' => $statement, 'citation' => []], array_values($statements));
}

it('matches the forbidden action and the thing it acts on', function (string $takeaway, string $rule, bool $isConflict): void {
    expect(LessonRuleConflictService::contradictedRule($takeaway, conflictRules($rule)) !== null)->toBe($isConflict);
})->with([
    'declaring a type in the create migration edits it' => [
        'Before the first stable release, declare the new type in the create migration too, and keep the altering migration for installed databases.',
        'Change the schema with new, additive migrations, and do not edit a create migration that production has run.', true,
    ],
    'adding a test for a create migration edits nothing' => [
        'Add a test for a create migration before it runs.',
        'Do not edit a create migration that production has run.', false,
    ],
    'changing invoices breaks a ban on changing invoices' => ['Change invoices before monthly close.', 'Never change invoices.', true],
    'a lesson that forbids the same thing agrees' => [
        'Do not edit a create migration that production has run; add a new additive migration instead.',
        'Do not edit a create migration that production has run.', false,
    ],
    'a narrower thing still needs every qualifier' => ['Reset the local database before the tests.', 'Never reset the production database.', false],
    'the same verb outside the known verbs' => ['Reset the production database after the import.', 'Never reset the production database.', true],
    'a coordinated verb shares the object' => ['Delete invoices that were sent twice.', 'Do not edit or delete invoices.', true],
    'the first coordinated verb too' => ['Edit invoices before sending them.', 'Do not edit or delete invoices.', true],
    // Time qualifiers never lift a conflict: a person decides at review.
    'another time of the same event' => ['Change invoices before monthly close.', 'Never change invoices after the monthly close.', true],
    'the same time of the same event' => ['Once the monthly close is done, change invoices with a credit note.', 'Never change invoices after the monthly close.', true],
    'an unqualified recommendation breaks a qualified ban' => ['Change invoices to fix wrong amounts.', 'Never change invoices after the monthly close.', true],
    'before is no opposite of unless' => ['Edit invoices before the reviewer approves.', 'Do not edit invoices unless the reviewer approves.', true],
    'if is no opposite of unless' => ['Edit invoices if the reviewer approves.', 'Do not edit invoices unless the reviewer approves.', true],
    'until against once' => ['Edit invoices until the export runs.', 'Never edit invoices once the export runs.', true],
    'the event runs past of' => ['Change invoices before the close of the quarter.', 'Never change invoices after the close of the year.', true],
    'an alternative in the ban' => ['Change invoices before the close.', 'Never change invoices after the close or after the audit.', true],
    'an alternative in the lesson' => ['Change invoices before the close or after the audit.', 'Never change invoices after the close.', true],
    'a comma after the qualifier' => ['Change invoices before the close, then record it.', 'Never change invoices after the close.', true],
    'a semicolon in the event' => ['Change invoices before the close; then file them.', 'Never change invoices after the close.', true],
    'possessive events' => ["Change invoices before the client's close.", "Never change invoices after the auditor's close.", true],
    'opposite times of another close' => ['Change invoices before annual close.', 'Never change invoices after monthly close.', true],
    'opposite times of another event' => ['Edit invoices before the audit.', 'Never edit invoices after the close.', true],
    'every coordinated object of the ban' => ['Delete customer receipts after the export.', 'Never delete customer invoices or customer receipts.', true],
    'every coordinated object of the lesson' => ['Delete customer invoices and customer receipts.', 'Never delete customer receipts.', true],
    'a positive clause after but' => ['Do not delete archived reports, but delete customer receipts.', 'Never delete customer receipts.', true],
    'a negative clause with coordinated verbs agrees' => ['Never edit or delete customer receipts.', 'Never delete customer receipts.', false],
    'a relative not stays positive' => ['Delete customer receipts that are not needed.', 'Never delete customer receipts.', true],
    'sharing words without the action' => ['Confirm the connection and worktree database before applying a migration.', 'Never reset the production database.', false],
]);

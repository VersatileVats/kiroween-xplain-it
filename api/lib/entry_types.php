<?php
declare(strict_types=1);

/**
 * Entry_Type registry for xit_credit_ledger.entry_type.
 *
 * Later specs add types by calling entry_type_register() from their own code;
 * existing registrations are never modified or removed.
 */

/**
 * Shared registry storage. Returned by reference so all helpers see one array.
 *
 * @return array<string, true>
 */
function &entry_type_store(): array
{
    static $types = [];
    return $types;
}

/**
 * Register an Entry_Type. Idempotent: registering an existing name is a no-op.
 *
 * Names must be lowercase snake_case, 1-50 chars (matches xit_credit_ledger.entry_type VARCHAR(50)).
 *
 * @throws InvalidArgumentException if the name is malformed
 */
function entry_type_register(string $name): void
{
    if (preg_match('/\A[a-z][a-z0-9_]{0,49}\z/', $name) !== 1) {
        throw new InvalidArgumentException(
            'Entry type must be lowercase snake_case, 1-50 characters, starting with a letter.'
        );
    }
    $types = &entry_type_store();
    $types[$name] = true;
}

function entry_type_is_registered(string $name): bool
{
    $types = &entry_type_store();
    return isset($types[$name]);
}

/**
 * All registered Entry_Types, in registration order.
 *
 * @return list<string>
 */
function entry_type_all(): array
{
    $types = &entry_type_store();
    return array_map('strval', array_keys($types));
}

// Bootstrap registrations for this spec.
entry_type_register('seed_grant');
entry_type_register('adjustment');
entry_type_register('welcome_grant');
// Spec 02: 20-credit explainer generation debit.
entry_type_register('explainer_generation');
// Spec 03: collab freeze, refund of a frozen amount, and the Creator's 50:50 share.
entry_type_register('collab_freeze');
entry_type_register('collab_refund');
entry_type_register('collab_share');
// Spec 04: Ghost Busters Quest_Reward payout.
entry_type_register('quest_reward');
// Puzzled Pixels rewards: credits paid for a solved Puzzle Round.
entry_type_register('puzzle_reward');

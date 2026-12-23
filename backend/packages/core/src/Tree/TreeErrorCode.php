<?php

declare(strict_types=1);

namespace BudgetPlan\Core\Tree;

enum TreeErrorCode: string
{
    // Строение дерева.
    case BadId = 'bad_id';
    case DuplicateId = 'duplicate_id';
    case EmptyName = 'empty_name';
    case NameTooLong = 'name_too_long';
    case DuplicateName = 'duplicate_name';
    case UnknownParent = 'unknown_parent';
    case ParentNotGroup = 'parent_not_group';
    case Cycle = 'cycle';
    case TypeRequired = 'type_required';
    case TypeNotAllowed = 'type_not_allowed';
    case GroupArchived = 'group_archived';
    case TooManyNodes = 'too_many_nodes';

    // Изменение дерева, в котором уже есть деньги и документы.
    case UsedEnvelopeRemoved = 'used_envelope_removed';
    case KindChanged = 'kind_changed';
    case TypeChanged = 'type_changed';
    case ArchivedWithBalance = 'archived_with_balance';
    case MainNotActiveEnvelope = 'main_not_active_envelope';
    case MainChanged = 'main_changed';
}

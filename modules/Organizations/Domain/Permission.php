<?php

declare(strict_types=1);

namespace Modules\Organizations\Domain;

/** What a member may do in an organization (design pack §6). */
enum Permission: string
{
    case ViewResources = 'resources.view';
    case ManageResources = 'resources.manage';
    case ViewBilling = 'billing.view';
    case ManageBilling = 'billing.manage';
    case ManageBillingDetails = 'billing.details';
    case ViewMembers = 'members.view';
    case ManageMembers = 'members.manage';
    case UpdateOrganization = 'organization.update';
    case TransferOwnership = 'organization.transfer';
}

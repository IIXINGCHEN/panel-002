<?php

namespace App\Enums;

enum Feature: string
{
    case StaffRoles = 'staff_roles';

    case CustomRoles = 'custom_roles';

    case Sso = 'sso';

    case Scim = 'scim';

    case CustomDomains = 'custom_domains';

    case OwnLogStorage = 'own_log_storage';

    case FleetStatusPage = 'fleet_status_page';

    case StatusPages = 'status_pages';

    case Automations = 'automations';

    case LoadBalancing = 'load_balancing';

    case ElasticScaling = 'elastic_scaling';

    /** SOC 2 and ISO 27001 evidence packs, and the access reviews that go in them. */
    case EvidencePacks = 'evidence_packs';
}

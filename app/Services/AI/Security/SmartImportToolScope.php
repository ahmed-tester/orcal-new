<?php

namespace App\Services\AI\Security;

enum SmartImportToolScope: string
{
    case COMPANY_SCOPED = 'company_scoped';
    case OPTIONAL_COMPANY_CATALOG = 'optional_company_catalog';
    case GLOBAL_EXPLICIT = 'global_explicit';
    case AUTHENTICATED_USER = 'authenticated_user';
    case DISABLED = 'disabled';
}

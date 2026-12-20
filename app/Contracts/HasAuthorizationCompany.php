<?php

namespace App\Contracts;

interface HasAuthorizationCompany
{
    public function authorizationCompanyId(bool $fresh = false): ?int;
}

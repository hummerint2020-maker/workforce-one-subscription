<?php

namespace WfoHq\Licensing\Domain;

enum LicenceStatus: string
{
    case Active = 'active';
    case Revoked = 'revoked';
}

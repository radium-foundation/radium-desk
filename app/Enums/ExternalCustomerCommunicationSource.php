<?php

namespace App\Enums;

enum ExternalCustomerCommunicationSource: string
{
    case RadiumBox = 'radiumbox.com';
    case RdServiceIn = 'rdservice.in';
    case RdServiceNet = 'rdservice.net';
}

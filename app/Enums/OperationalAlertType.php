<?php

namespace App\Enums;

enum OperationalAlertType: string
{
    case LowStock = 'low_stock';
    case ShiprocketException = 'shiprocket_exception';
    case Acpl = 'acpl';
    case CashEntry = 'cash_entry';
    case ChannelIngestRejected = 'channel_ingest_rejected';
}
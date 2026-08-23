<?php

declare(strict_types=1);

namespace Endroid\QrCode;

if ( ! defined( 'ABSPATH' ) ) exit; // Exit if accessed directly

enum RoundBlockSizeMode: string
{
    case Enlarge = 'enlarge';
    case Margin = 'margin';
    case None = 'none';
    case Shrink = 'shrink';
}

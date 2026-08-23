<?php

declare(strict_types=1);

namespace Endroid\QrCode\Label;

if ( ! defined( 'ABSPATH' ) ) exit; // Exit if accessed directly

enum LabelAlignment: string
{
    case Center = 'center';
    case Left = 'left';
    case Right = 'right';
}

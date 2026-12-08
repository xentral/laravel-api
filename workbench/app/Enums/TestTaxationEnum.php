<?php declare(strict_types=1);

namespace Workbench\App\Enums;

enum TestTaxationEnum: string
{
    case Domestic = 'domestic';
    case Eu = 'eu';
    case Export = 'export';

    public const MAPPING = [
        0 => self::Domestic,
        1 => self::Eu,
        2 => self::Export,
    ];
}

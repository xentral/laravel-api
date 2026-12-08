<?php declare(strict_types=1);

namespace Workbench\App\Enums;

enum TestContactChannelEnum: string
{
    case Email = 'email';
    case Phone = 'phone';
    case Letter = 'letter';

    public const MAPPING = [
        'email' => self::Email,
        'telefon' => self::Phone,
        'anruf' => self::Phone,
        'brief' => self::Letter,
    ];
}

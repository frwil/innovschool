<?php

namespace App\Contract;

enum GenderEnum: string
{
    case MALE = 'male';
    case FEMALE = 'female';
    // Ajoutez une valeur par défaut si nécessaire
    case UNKNOWN = '';

    /**
     * Conversion tolérante : toute valeur absente, vide ou inconnue
     * (ex. « unknown ») retombe sur UNKNOWN au lieu de lever un ValueError.
     */
    public static function fromAny(?string $value): self
    {
        return self::tryFrom((string) $value) ?? self::UNKNOWN;
    }
}
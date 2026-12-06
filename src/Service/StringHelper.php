<?php
namespace App\Service;

use Symfony\Component\String\UnicodeString;

class StringHelper
{
    public function toUpperNoAccent(string $str): string
    {
        // Translittération portable (table de translittération de Symfony,
        // indépendante d'iconv : sur glibc « è » devient « e` » et laisse
        // des caractères parasites transformés en espaces).
        $str = (new UnicodeString($str))->ascii()->toString();
        // Remplace tout ce qui n'est pas lettre ou chiffre par un espace
        $str = preg_replace('/[^A-Za-z0-9]/', ' ', $str);
        // Met en majuscule
        $str = strtoupper($str);
        // Supprime les espaces multiples
        $str = preg_replace('/\s+/', ' ', $str);
        // Trim
        return trim($str);
    }
}
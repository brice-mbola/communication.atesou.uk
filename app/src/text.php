<?php
declare(strict_types=1);

/** Minuscules sans accents, pour comparer les phrases. */
function knowledge_search_normalize(string $value): string
{
    // Table explicite : iconv //TRANSLIT dépend de la locale du conteneur.
    return strtr(mb_strtolower($value, 'UTF-8'), [
        'à'=>'a','â'=>'a','ä'=>'a','á'=>'a','ã'=>'a','ç'=>'c','é'=>'e','è'=>'e','ê'=>'e','ë'=>'e',
        'î'=>'i','ï'=>'i','í'=>'i','ì'=>'i','ô'=>'o','ö'=>'o','ó'=>'o','ò'=>'o','õ'=>'o','ñ'=>'n',
        'ù'=>'u','û'=>'u','ü'=>'u','ú'=>'u','ÿ'=>'y','œ'=>'oe','æ'=>'ae','’'=>"'",
    ]);
}

<?php
declare(strict_types=1);
namespace App\Service;

/** Stable, request-scoped references. No model, OCR, language guessing or external requests. */
final class ResumeSourceMap
{
    public function units(string $text): array
    {
        $units=[];
        foreach (preg_split('/\R/u',$text) as $line) {
            $line=trim($line);
            while ($line!=='') {
                $piece=mb_substr($line,0,800);
                if (mb_strlen($line)>800 && ($space=mb_strrpos($piece,' '))!==false && $space>400) { $piece=mb_substr($piece,0,$space); }
                $units[]=['id'=>sprintf('s%04d',count($units)+1),'text'=>$piece];
                $line=ltrim(mb_substr($line,mb_strlen($piece)));
            }
        }
        if (count($units)>2000) { throw new \InvalidArgumentException('Source text has too many units.'); }
        return $units;
    }
}

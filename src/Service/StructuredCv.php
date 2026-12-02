<?php
declare(strict_types=1);
namespace App\Service;

/** Presentation is deterministic; AI supplies content, never headings, markup or layout. */
final class StructuredCv
{
    private const LABELS=[
        'en'=>['profile'=>'Profile','skills'=>'Skills','experience'=>'Experience','education'=>'Education','projects'=>'Projects','certificates'=>'Certificates','languages'=>'Languages','additional'=>'Additional information','links'=>'Links'],
        'pl'=>['profile'=>'Profil','skills'=>'Umiejętności','experience'=>'Doświadczenie','education'=>'Wykształcenie','projects'=>'Projekty','certificates'=>'Certyfikaty','languages'=>'Języki','additional'=>'Dodatkowe informacje','links'=>'Linki'],
        'uk'=>['profile'=>'Профіль','skills'=>'Навички','experience'=>'Досвід','education'=>'Освіта','projects'=>'Проєкти','certificates'=>'Сертифікати','languages'=>'Мови','additional'=>'Додаткова інформація','links'=>'Посилання'],
    ];
    public function layout(array $cv,string $language,array $links): array
    {
        $labels=self::LABELS[$language]??self::LABELS['en'];$sections=[];
        $add=static function(string $kind,array $blocks)use(&$sections,$labels):void {
            if ($blocks!==[]) { $sections[]=['kind'=>$kind,'heading'=>$labels[$kind],'blocks'=>$blocks,
                'characters'=>mb_strlen(json_encode($blocks,JSON_UNESCAPED_UNICODE|JSON_THROW_ON_ERROR))]; }
        };
        $contactLinks=(new CvLinks())->extract(implode("\n",$cv['contacts']));
        $links=array_values(array_diff($links,$contactLinks));
        if ($links!==[]) { $add('links',array_map(static fn($url)=>['type'=>'paragraph','text'=>$url],$links)); }
        $add('profile',array_map(static fn($text)=>['type'=>'paragraph','text'=>$text],$cv['summary']));
        $add('skills',array_map(static fn($text)=>['type'=>'skill','text'=>$text],$cv['skills']));
        foreach (['experience','projects','education','certificates'] as $section) {
            $blocks=[];
            foreach ($cv['records'] as $record) {
                if ($record['section']!==$section) { continue; }
                $heading=implode(' · ',array_filter([$record['organization'],$record['title']],static fn($value)=>$value!==''));
                if ($heading!=='') { $blocks[]=['type'=>'subheading','text'=>$heading]; }
                if ($record['period']!=='') { $blocks[]=['type'=>'meta','text'=>$record['period']]; }
                if ($record['details']!==[]) { $blocks[]=['type'=>'list','items'=>$record['details']]; }
            }
            $add($section,$blocks);
        }
        foreach (['languages','additional'] as $section) { $add($section,array_map(static fn($text)=>['type'=>'paragraph','text'=>$text],$cv[$section])); }
        return (new PreparedCvLayout())->assemble($cv['name'],$cv['headline'],$cv['contacts'],$sections);
    }
    public function text(array $cv,string $language,array $links): string
    {
        $layout=$this->layout($cv,$language,$links);$lines=array_filter([$layout['name'],$layout['headline'],...$layout['contacts']],static fn($line)=>$line!=='');
        foreach ($layout['rows'] as $row) {
            foreach ($row as $section) {
                $lines[]='';$lines[]=mb_strtoupper($section['heading']);
                foreach ($section['blocks'] as $block) {
                    if ($block['type']==='list') { foreach ($block['items'] as $text) { $lines[]='- '.$text; } }
                    else { $lines[]=$block['text']; }
                }
            }
        }
        return implode("\n",$lines);
    }
}

<?php
declare(strict_types=1);
namespace App\Service;

use App\Entity\LocalWorkRequest;

/** Authoritative assembly. An AI response cannot choose HTML, recipients, templates or account IDs. */
final class StructuredWorkResult
{
    public function validate(array $data,LocalWorkRequest $job,array $sourceLinks): array
    {
        (new StructuredResultSchema())->validate($data);
        if ($data['request_id']!==$job->id || $data['source_sha256']!==$job->input['source_sha256']) { throw new \InvalidArgumentException('Result belongs to another request or source.'); }
        $metadata=(new LocalWorkProtocol())->metadata($data,$job,$sourceLinks,3);$language=$metadata['language'];
        $settings=(new LocalSearchSettings())->forInput($job->input);
        $expected=$settings['requested_language']==='auto'?($data['resume_language']==='other'?($job->input['output_language_hint']??$job->locale):$data['resume_language']):$settings['requested_language'];
        if ($language!==$expected || ($data['resume_language']==='other' && $data['notes']===[])) { throw new \InvalidArgumentException('Result language does not match the CV or explicit choice.'); }
        $source=$this->normalized($job->input['resume_text']);
        $units=array_column((new ResumeSourceMap())->units($job->input['resume_text']),'text','id');
        $candidate=$data['candidate'];
        foreach ([$candidate['name'],$candidate['headline'],...$candidate['contact_lines']] as $value) { $this->immutable($value,$source); }
        $records=[];$baselineChanges=[];
        foreach ($candidate['records'] as $record) {
            if (!preg_match('/^[a-zA-Z0-9_-]{1,24}$/D',$record['id']) || isset($records[$record['id']])) { throw new \InvalidArgumentException('Invalid or duplicate candidate record ID.'); }
            foreach (['organization','title','period'] as $key) { $this->immutable($record[$key],$source); }
            $record['details']=$this->statements($record['details'],$units,false,$baselineChanges);
            $records[$record['id']]=$record;
        }
        $base=['name'=>trim($candidate['name']),'headline'=>trim($candidate['headline']),'contacts'=>$candidate['contact_lines'],'records'=>array_values($records)];
        foreach (['summary','skills','languages','additional'] as $section) {
            if (in_array($section,['languages','additional'],true) && array_filter($candidate[$section],static fn($item)=>$item['kind']!=='source')) {
                throw new \InvalidArgumentException('Language levels and additional factual details must remain source text.');
            }
            $base[$section]=$this->statements($candidate[$section],$units,false,$baselineChanges);
        }
        $matches=[];$seen=[];$prepared=0;$catalog=new LocalSearchSettings();
        foreach ($data['matches'] as $match) {
            $url=$match['url'];$site=$catalog->sourceForUrl($url);
            if (!in_array($site,$settings['selected_sources'],true) || $site!==$match['source'] || isset($seen[$url]) || trim($match['title'])==='' || trim($match['description'])==='') {
                throw new \InvalidArgumentException('Distinct selected-site vacancies and their descriptions are required.');
            }
            $date=\DateTimeImmutable::createFromFormat('!Y-m-d',$match['checked_at'],new \DateTimeZone('Europe/Warsaw'));
            $today=new \DateTimeImmutable('today',new \DateTimeZone('Europe/Warsaw'));
            if (!$date || $date->format('Y-m-d')!==$match['checked_at'] || $date>$today || ($job->status!=='completed' && $date<$today->modify('-7 days'))) { throw new \InvalidArgumentException('Vacancy verification must be recent.'); }
            $seen[$url]=true;$changes=$baselineChanges;$cv=$base;$tailoring=$match['cv'];$inference=$settings['adaptation_mode']==='enhanced';
            foreach (['summary','skills'] as $section) {
                if ($tailoring[$section]!==[]) { $cv[$section]=$this->statements($tailoring[$section],$units,$inference,$changes); }
            }
            $changed=[];
            foreach ($tailoring['record_changes'] as $change) {
                $id=$change['record_id'];
                if (!isset($records[$id]) || isset($changed[$id]) || !in_array($records[$id]['section'],['experience','projects'],true)) { throw new \InvalidArgumentException('Only known experience/project details can be tailored.'); }
                $changed[$id]=$this->statements($change['details'],$units,$inference,$changes);
            }
            foreach ($cv['records'] as &$record) { if (isset($changed[$record['id']])) { $record['details']=$changed[$record['id']]; } } unset($record);
            $make=$tailoring['status']==='prepare';
            if ($make && ($cv['name']==='' || ($cv['summary']===[] && $cv['skills']===[] && $cv['records']===[]))) { throw new \InvalidArgumentException('A prepared CV needs a source name and substantive content.'); }
            if (!$make && ($tailoring['summary']!==[] || $tailoring['skills']!==[] || $tailoring['record_changes']!==[])) { throw new \InvalidArgumentException('Skipped CV must not carry hidden adaptations.'); }
            $changes=$make?array_values(array_unique($changes,SORT_REGULAR)):[];
            $cvText=$make?(new StructuredCv())->text($cv,$language,$sourceLinks):'';
            if (mb_strlen($cvText)>30000) { throw new \InvalidArgumentException('Prepared CV exceeds its content limit.'); }
            foreach ((new CvLinks())->extract($cvText) as $destination) {
                if (!in_array($destination,$sourceLinks,true)) { throw new \InvalidArgumentException('CV content introduced an unknown link.'); }
            }
            $labels=$this->labels($language);$inferences=count(array_filter($changes,static fn($change)=>$change['kind']==='inference'));
            $conclusion=$make?($inferences?$labels['inferences']:$labels['supported']):$labels['skipped'];
            $matches[]=[...array_intersect_key($match,array_flip(['source','title','company','url','location','salary','checked_at','description'])),
                'fit'=>implode("\n",$match['fit'])?:$labels['unknown'],'gaps'=>implode("\n",$match['gaps'])?:$labels['unknown'],
                'conclusion'=>$conclusion,'adaptations'=>$changes,'cv_data'=>$make?$cv:null,
                'cv_text'=>$cvText,
                'evidence'=>array_values(array_unique(array_column($changes,'basis')))];
            $prepared+=(int)$make;
        }
        $labels=$this->labels($language);
        return ['request_id'=>$job->id,'source_sha256'=>$job->input['source_sha256'],...$metadata,
            'summary'=>sprintf($labels['summary'],count($matches),$prepared).($data['notes']!==[]?"\n".implode("\n",$data['notes']):''),
            'notes'=>$data['notes'],'resume_language'=>$data['resume_language'],
            'payload_sha256'=>(new StructuredResultSchema())->fingerprint($data),'matches'=>$matches];
    }
    private function normalized(string $value): string { return trim(preg_replace('/\s+/u',' ',$value)); }
    private function immutable(string $value,string $source): void
    {
        if ($value!=='' && !str_contains($source,$this->normalized($value))) { throw new \InvalidArgumentException('Identity, employer, title and dates must preserve source text.'); }
    }
    private function statements(array $items,array $units,bool $allowInference,array &$changes): array
    {
        $text=[];
        foreach ($items as $item) {
            if (trim($item['text'])==='' || $item['source_ids']===[] || count(array_unique($item['source_ids']))!==count($item['source_ids'])) { throw new \InvalidArgumentException('Each CV statement needs source references.'); }
            $quotes=[];
            foreach ($item['source_ids'] as $id) { $quotes[]=$units[$id]??throw new \InvalidArgumentException('Unknown source reference.'); }
            if ($item['kind']==='source' && !str_contains($this->normalized(implode("\n",$quotes)),$this->normalized($item['text']))) { throw new \InvalidArgumentException('A copied statement must occur in its referenced source.'); }
            if ($item['kind']==='inference' && !$allowInference) { throw new \InvalidArgumentException('Inference is forbidden in the baseline or strict mode.'); }
            if ($item['kind']!=='source') { $changes[]=['kind'=>$item['kind'],'description'=>trim($item['text']),'basis'=>implode("\n",$quotes),'source_ids'=>$item['source_ids']]; }
            $text[]=trim($item['text']);
        }
        return $text;
    }
    private function labels(string $language): array
    {
        return match($language) {
            'pl'=>['summary'=>'Znalezione oferty: %d. Przygotowane CV: %d.','supported'=>'Dostosowano sformułowania i kolejność na podstawie CV. Nie dodano założeń o nowych umiejętnościach.','inferences'=>'CV zawiera poniższe niepotwierdzone założenia. Każde wymaga potwierdzenia przed użyciem CV.','skipped'=>'Nie przygotowano CV dla tej oferty. Sprawdź dopasowanie i braki poniżej.','unknown'=>'Nie podano.'],
            'uk'=>['summary'=>'Знайдено вакансій: %d. Підготовлено CV: %d.','supported'=>'Формулювання та акценти адаптовано на основі CV. Припущень про нові навички не додано.','inferences'=>'CV містить наведені нижче непідтверджені припущення. Кожне потребує підтвердження перед використанням CV.','skipped'=>'CV для цієї вакансії не підготовлено. Перегляньте відповідність і прогалини нижче.','unknown'=>'Не вказано.'],
            default=>['summary'=>'Vacancies found: %d. CVs prepared: %d.','supported'=>'Wording and emphasis were adapted from the source CV. No new skill assumptions were added.','inferences'=>'The CV contains the unconfirmed assumptions listed below. Confirm each one before using the CV.','skipped'=>'No CV was prepared for this vacancy. Review the fit and gaps below.','unknown'=>'Not provided.'],
        };
    }
}

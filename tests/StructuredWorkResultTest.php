<?php
declare(strict_types=1);
namespace App\Tests;

use App\Entity\{LocalWorkRequest,User};
use App\Service\{LocalWork,ResumeSourceMap,StructuredCv,StructuredWorkResult};
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class StructuredWorkResultTest extends TestCase
{
    public static function fixture(): array
    {
        $data=json_decode(file_get_contents(__DIR__.'/Fixtures/structured-work.json'),true,32,JSON_THROW_ON_ERROR);
        $data['result']['matches'][0]['checked_at']=(new \DateTimeImmutable('today',new \DateTimeZone('Europe/Warsaw')))->format('Y-m-d');
        $job=new LocalWorkRequest(new User());$job->id=$data['package']['request_id'];$job->locale='uk';$job->input=$data['package']['input'];
        return [$data['package'],$data['result'],$job];
    }
    public function testCodeBuildsCompleteCvAndLocalizedConclusionsFromOneBaseline(): void
    {
        [$package,$wire,$job]=self::fixture();
        $clean=(new StructuredWorkResult())->validate($wire,$job,$package['input']['resume_links']);
        self::assertSame('pl',$clean['language']);self::assertStringContainsString('Przygotowane CV: 1',$clean['summary']);
        $match=$clean['matches'][0];self::assertStringContainsString('potwierdzenia',$match['conclusion']);
        self::assertCount(3,$match['adaptations']);self::assertSame('inference',$match['adaptations'][1]['kind']);
        self::assertSame('Rozwój aplikacji PHP i integracji REST API.',$match['adaptations'][1]['basis']);
        foreach (['Jan Testowy','Example Studio','Uczelnia Testowa','Informatyka','Certyfikat PHP','2021 - 2026','Polski B2','Portfolio API',...array_slice($package['input']['resume_links'],1)] as $text) {
            self::assertStringContainsString($text,$match['cv_text']);
        }
        self::assertStringNotContainsString('cv_text',json_encode($wire));
        self::assertStringContainsString('Podstawy SQL',$match['cv_text']);
        self::assertSame($package['input']['resume_text'],implode("\n",array_column((new ResumeSourceMap())->units($package['input']['resume_text']),'text')));
    }
    public static function invalidChanges(): iterable
    {
        foreach (['source','inference','identity','employer','period','education','link','language','recipient','template','date','source_site','duplicate','record','mixed_request','copied_claim','hidden_link'] as $case) { yield $case=>[$case]; }
    }
    #[DataProvider('invalidChanges')]
    public function testInvalidOrCrossRequestOutputIsRejected(string $case): void
    {
        [$package,$wire,$job]=self::fixture();
        switch ($case) {
            case 'source':$wire['matches'][0]['cv']['summary'][0]['source_ids']=['s9999'];break;
            case 'inference':$job->input['adaptation_mode']='strict';break;
            case 'identity':$wire['candidate']['name']='Another person';break;
            case 'employer':$wire['candidate']['records'][0]['organization']='Invented Ltd';break;
            case 'period':$wire['candidate']['records'][0]['period']='2000 - 2026';break;
            case 'education':$wire['matches'][0]['cv']['record_changes'][0]['record_id']='r3';break;
            case 'link':$wire['candidate_links'][0]['url']='https://github.com/other-person';break;
            case 'language':$wire['language']='uk';break;
            case 'recipient':$wire['email_to']='attacker@example.test';break;
            case 'template':$wire['matches'][0]['cv']['html']='<script>bad</script>';break;
            case 'date':$wire['matches'][0]['checked_at']='2020-01-01';break;
            case 'source_site':$wire['matches'][0]['url']='https://evil.example/offer';break;
            case 'duplicate':$wire['matches'][]=$wire['matches'][0];break;
            case 'record':$wire['matches'][0]['cv']['record_changes'][0]['record_id']='unknown';break;
            case 'mixed_request':$wire['request_id']=str_repeat('c',32);break;
            case 'copied_claim':$wire['candidate']['languages'][0]['text']='Polski C2';break;
            case 'hidden_link':$wire['matches'][0]['cv']['summary'][0]['text']='Portfolio https://evil.example/another-candidate';break;
        }
        $this->expectException(\InvalidArgumentException::class);
        (new StructuredWorkResult())->validate($wire,$job,$package['input']['resume_links']);
    }
    public function testEmptySearchAndSkippedCvAreValidWithoutInventedContent(): void
    {
        [$package,$wire,$job]=self::fixture();$wire['matches'][0]['cv']=['status'=>'skip','summary'=>[],'skills'=>[],'record_changes'=>[]];
        $clean=(new StructuredWorkResult())->validate($wire,$job,$package['input']['resume_links']);
        self::assertNull($clean['matches'][0]['cv_data']);self::assertSame('',$clean['matches'][0]['cv_text']);
        $wire['matches']=[];$wire['candidate']['name']='';$wire['candidate']['records']=[];
        $clean=(new StructuredWorkResult())->validate($wire,$job,$package['input']['resume_links']);self::assertSame([],$clean['matches']);
    }
    public function testSourceUnitBoundariesAreStableAndLongInputsLoseNoText(): void
    {
        $source=str_repeat('PHP development ',120)."\n\nSecond line.";$map=new ResumeSourceMap();
        $first=$map->units($source);self::assertSame($first,$map->units($source));
        self::assertSame(preg_replace('/\s+/',' ',trim($source)),implode(' ',array_column($first,'text')));
        self::assertSame('s0001',$first[0]['id']);
    }
}

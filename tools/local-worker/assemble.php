<?php
declare(strict_types=1);

use App\Entity\{LocalWorkRequest,User};
use App\Service\{BrandPalette,CvPdfRenderer,LocalSearchSettings,LocalWorkInstructions,ResumeSourceMap,StructuredResultSchema,StructuredWorkResult};

require dirname(__DIR__,2).'/vendor/autoload.php';

function save(string $path,string $bytes): void {
    if (is_link($path)) { throw new RuntimeException('Redirected output.'); }
    $temporary=tempnam(dirname($path),'.assemble-');
    if ($temporary===false) { throw new RuntimeException('Temporary file unavailable.'); }
    try { chmod($temporary,0600);if (file_put_contents($temporary,$bytes)!==strlen($bytes)) { throw new RuntimeException('Incomplete write.'); } if (!rename($temporary,$path)) { throw new RuntimeException('Atomic save failed.'); } }
    finally { if (is_file($temporary)) { unlink($temporary); } }
}
function encoded(mixed $value,int $flags=JSON_PRETTY_PRINT): string { return json_encode($value,JSON_UNESCAPED_UNICODE|$flags|JSON_THROW_ON_ERROR)."\n"; }
try {
    $action=$argv[1]??'';$folder=realpath($argv[2]??'');
    if (!in_array($action,['prepare','assemble'],true) || !$folder || is_link($argv[2]) || !preg_match('/^[a-f0-9]{32}$/D',basename($folder))) { throw new RuntimeException('Invalid job folder.'); }
    if (is_link($folder.'/package.json') || is_link($folder.'/result.json')) { throw new RuntimeException('Redirected input or result.'); }
    $package=json_decode(file_get_contents($folder.'/package.json'),true,32,JSON_THROW_ON_ERROR);
    if (($package['request_id']??null)!==basename($folder) || !preg_match('/^[a-f0-9]{64}$/D',$package['input']['source_sha256']??'')) { throw new RuntimeException('Invalid package identity.'); }
    $settings=(new LocalSearchSettings())->forInput($package['input']);
    $sourceLinks=$package['input']['resume_links']??[];
    $units=(new ResumeSourceMap())->units($package['input']['resume_text']);
    $project=dirname(__DIR__,2);
    if ($action==='prepare') {
        $selected=array_intersect_key(LocalSearchSettings::SOURCES,array_flip($settings['selected_sources']));
        foreach ($selected as $site=>$source) {
            $remote=$package['selected_sources'][$site]??[];
            $tip=array_key_exists('search_tip',$remote)?$remote['search_tip']:LocalSearchSettings::SEARCH_TIPS[$site];
            if ($tip!==null) { $selected[$site]['search_tip']=$tip; }
        }
        $knowledge=array_values(array_filter($package['knowledge']??[],static fn($entry)=>in_array($entry['site']??'general',['general',...$settings['selected_sources']],true)));
        usort($knowledge,static fn($a,$b)=>(($b['scope']??'')==='private')<=>(($a['scope']??'')==='private'));
        $omitted=max(0,count($knowledge)-12);$knowledge=array_slice($knowledge,0,12);
        foreach ($knowledge as $i=>$entry) {
            $knowledge[$i]=array_intersect_key($entry,array_flip(['site','scope','title','content','reviewed_at','source_url']));
            if (mb_strlen($entry['content']??'')>4000) {
                $knowledge[$i]['content']=mb_substr($entry['content'],0,4000);
                $knowledge[$i]['content_truncated']=true;
            }
        }
        save($folder.'/ai-input.json',encoded(['protocol_version'=>3,'request_id'=>$package['request_id'],'source_sha256'=>$package['input']['source_sha256'],
            'processing_date'=>(new DateTimeImmutable('today',new DateTimeZone('Europe/Warsaw')))->format('Y-m-d'),
            'resume_units'=>$units,'resume_links'=>$sourceLinks,'search_request'=>$package['input']['search_request']??'',
            'user_preferences'=>$package['input']['user_preferences']??[],...$settings,
            'output_language_hint'=>$package['input']['output_language_hint']??$package['locale']??'en',
            'selected_sources'=>$selected,'knowledge'=>$knowledge,'knowledge_entries_omitted'=>$omitted],JSON_UNESCAPED_SLASHES));
        save($folder.'/ai-result.schema.json',encoded((new StructuredResultSchema())->schema(),JSON_UNESCAPED_SLASHES));
        save($folder.'/AI-TASK.md',LocalWorkInstructions::structured()."\n");
        echo encoded(['prepared'=>true,'protocol_version'=>3,'source_units'=>count($units),'model_calls'=>0]);exit;
    }
    $input=$folder.'/ai-result.json';
    if (!is_file($input) || is_link($input) || filesize($input)>500000) { throw new RuntimeException('Invalid AI output file.'); }
    $wire=json_decode(ltrim(file_get_contents($input),"\xef\xbb\xbf"),true,32,JSON_THROW_ON_ERROR);
    if (is_file($folder.'/result.json') && json_decode(file_get_contents($folder.'/result.json'),true)!==$wire) { throw new RuntimeException('Existing reviewed result preserved; archive it explicitly before replacing.'); }
    $job=new LocalWorkRequest(new User());$job->id=$package['request_id'];$job->input=$package['input'];$job->locale=$package['locale']??'en';
    $clean=(new StructuredWorkResult())->validate($wire,$job,$sourceLinks);$job->result=$clean;$job->status='completed';
    $output=$folder.'/preview';
    if (is_link($output) || (!is_dir($output) && !mkdir($output,0700))) { throw new RuntimeException('Invalid preview directory.'); }
    $language=$clean['language'];$translator=new Symfony\Component\Translation\Translator($language);
    $translator->addLoader('yaml',new Symfony\Component\Translation\Loader\YamlFileLoader());
    foreach (['uk','pl','en'] as $locale) { $translator->addResource('yaml',$project.'/translations/messages.'.$locale.'.yaml',$locale); }
    $twig=new Twig\Environment(new Twig\Loader\FilesystemLoader($project.'/templates'),['strict_variables'=>true]);
    $twig->addExtension(new Symfony\Bridge\Twig\Extension\TranslationExtension($translator));$twig->addGlobal('brand',new BrandPalette($project));
    $twig->addFunction(new Twig\TwigFunction('asset',static fn($path)=>'/assets/'.$path));
    $twig->addFunction(new Twig\TwigFunction('path',static fn($name,$args=[])=>$name==='app_local_cv'?'cv-'.($args['index']+1).'.pdf':'#'));
    $twig->addFunction(new Twig\TwigFunction('csrf_token',static fn($name)=>'offline-preview'));
    $twig->addFunction(new Twig\TwigFunction('is_granted',static fn($role)=>false));
    $twig->addFunction(new Twig\TwigFunction('importmap',static fn(...$args)=>''));
    $request=Symfony\Component\HttpFoundation\Request::create('/');$request->setLocale($language);
    $twig->addGlobal('app',['request'=>$request,'user'=>['email'=>'offline-preview'],'flashes'=>[]]);
    $renderer=new CvPdfRenderer($twig,$project,'https://rh-additional.usermd.net');$count=0;
    foreach ($clean['matches'] as $index=>$match) {
        if ($match['cv_data']===null) { continue; }
        save($output.'/cv-'.($index+1).'.pdf',$renderer->renderStructured($match['cv_data'],$sourceLinks,$language,$clean['candidate_links']));$count++;
    }
    $html=$twig->render('local_work/result.html.twig',['job'=>$job,'resultLocale'=>$language,'sourceCatalog'=>LocalSearchSettings::SOURCES]);
    $fonts=str_replace('../fonts/zakon/','file:///'.str_replace('\\','/',$project).'/assets/fonts/zakon/',file_get_contents($project.'/assets/styles/fonts.css'));
    $css=$fonts."\n".file_get_contents($project.'/assets/styles/brand.css')."\n".file_get_contents($project.'/assets/styles/app.css');
    $html=preg_replace('~<link[^>]+(?:rel="stylesheet"|rel="preload")[^>]*>~','',$html);
    $html=str_replace('</head>','<style>'.$css.'</style></head>',$html);
    // Offline previews have no publishing/deletion/account actions.
    $html=preg_replace('~<form\b.*?</form>~s','',$html);save($output.'/result.html',$html);
    $email=$twig->render('email/result.html.twig',[
        'subject'=>$translator->trans('batch.mail_subject'),'body'=>$translator->trans('batch.mail_body'),
        'button'=>$translator->trans('batch.open'),'link'=>'result.html','origin'=>'','locale'=>$language]);
    save($output.'/email.html',str_replace('</head>','<style>'.$fonts.'</style></head>',$email));
    save($output.'/rendered-result.json',encoded($clean));
    // Promote only after ALL validation/rendering succeeded. Server independently rebuilds presentation on publication.
    $bytes=encoded($wire);
    if (strlen($bytes)>500000) { throw new RuntimeException('Prepared document exceeds transfer limit.'); }
    save($folder.'/result.json',$bytes);
    save($folder.'/assembly.json',encoded(['protocol_version'=>3,'source_sha256'=>$wire['source_sha256'],'result_sha256'=>hash('sha256',$bytes),'prepared_cvs'=>$count,'email_sent'=>false]));
    echo encoded(['assembled'=>true,'prepared_cvs'=>$count,'result'=>'result.json','preview'=>'preview/result.html','email_sent'=>false,'model_calls'=>0]);
} catch (Throwable) {
    fwrite(STDERR,"WorkLook: local assembly failed validation or rendering. Source and AI output preserved; no upload or email.\n");exit(1);
}

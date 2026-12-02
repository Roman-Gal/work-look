<?php
declare(strict_types=1);
namespace App\Service;

/** The same bounded contract is used by local Codex and authoritative server validation. */
final class StructuredResultSchema
{
    public function schema(): array
    {
        return json_decode(file_get_contents(dirname(__DIR__,2).'/resources/local-work/result-v3.schema.json'),true,32,JSON_THROW_ON_ERROR);
    }
    public function fingerprint(array $value): string
    {
        $canonical=function(mixed $item)use(&$canonical):mixed {
            if (!is_array($item)) { return $item; }
            if (!array_is_list($item)) { ksort($item); }
            return array_map($canonical,$item);
        };
        return hash('sha256',json_encode($canonical($value),JSON_THROW_ON_ERROR));
    }
    public function validate(mixed $value,?array $schema=null): void
    {
        $schema??=$this->schema();
        $valid=match($schema['type']) {
            'object'=>is_array($value) && ($value===[] || !array_is_list($value)),
            'array'=>is_array($value) && array_is_list($value), 'string'=>is_string($value), 'integer'=>is_int($value), default=>false,
        };
        if (!$valid || (isset($schema['enum']) && !in_array($value,$schema['enum'],true))) { throw new \InvalidArgumentException('Invalid structured result contract.'); }
        if ($schema['type']==='object') {
            $keys=array_keys($value);$expected=$schema['required'];sort($keys);sort($expected);
            if ($keys!==$expected) { throw new \InvalidArgumentException('Missing or unexpected structured fields.'); }
            foreach ($schema['properties'] as $key=>$child) { $this->validate($value[$key],$child); }
        } elseif ($schema['type']==='array') {
            if (count($value)>$schema['maxItems']) { throw new \InvalidArgumentException('Too many structured items.'); }
            foreach ($value as $item) { $this->validate($item,$schema['items']); }
        } elseif ($schema['type']==='string' && (mb_strlen($value)>$schema['maxLength'] || preg_match('/[\x00-\x08\x0b\x0c\x0e-\x1f\x7f]/',$value))) {
            throw new \InvalidArgumentException('Invalid structured text.');
        }
    }
}

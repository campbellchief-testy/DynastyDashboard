<?php
declare(strict_types=1);

function storedOpenAiKey(): string
{
    static $cache=[];
    $home=getenv('DYNASTY_HOME') ?: (function_exists('config') ? config()['dir'] : '');
    if (!$home) return '';
    $path=$home.'/openai.key';
    if (isset($cache[$path])) return $cache[$path];
    if (!is_file($path)) return '';
    if (is_link($path) || (fileperms($path)&0077)!==0 || !is_readable($path)) {
        throw new RuntimeException('Check the owner and 0600 permissions of the private OpenAI key.');
    }
    return $cache[$path]=trim((string)file_get_contents($path));
}

function chatKey(): string
{
    return storedOpenAiKey() ?: getenv('OPENAI_API_KEY') ?: getenv('OPENAPI_KEY') ?: '';
}

function redactKey(string $text): string
{
    foreach ([storedOpenAiKey(),getenv('OPENAI_API_KEY'),getenv('OPENAPI_KEY')] as $secret) {
        if ($secret!==false && $secret!=='') $text=str_replace($secret,'[redacted]',$text);
    }
    return $text;
}

function agentEnvironment(bool $needsModel): array
{
    $env=getenv();
    unset($env['OPENAPI_KEY'],$env['OPENAI_API_KEY']);
    if ($needsModel && ($key=chatKey())!=='') $env['OPENAI_API_KEY']=$key;
    if ($needsModel && function_exists('config') && !empty(config()['agent_model'])) {
        $env['OPENAI_MODEL']=config()['agent_model'];
    }
    return $env;
}

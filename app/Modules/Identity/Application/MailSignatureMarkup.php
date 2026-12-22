<?php

namespace App\Modules\Identity\Application;

use DOMDocument;
use DOMNode;
use DOMElement;
use InvalidArgumentException;

/** Canonical signature fragment: only fixed, verified company raster icons; no active content. */
final class MailSignatureMarkup
{
    private const TAGS = ['div','p','br','span','table','thead','tbody','tfoot','tr','td','th','caption','colgroup','col','h1','h2','h3','h4','h5','h6','ul','ol','li','b','strong','em','i','u','s','small','big','sup','sub','blockquote','pre','code','hr','center','font','a','img'];
    private const VOID = ['br','hr','col','img'];
    private const DROP = ['head','script','style','iframe','object','embed','svg','math','audio','video','template','form','button','select','textarea','input','link','meta','base'];
    private const BLOCK = ['div','p','br','hr','tr','li','h1','h2','h3','h4','h5','h6','blockquote','pre'];
    private const PROPS = 'color background-color border border-color border-style border-width border-top border-bottom border-left border-right border-collapse border-spacing border-radius font font-size font-family font-weight font-style line-height text-align text-decoration vertical-align padding padding-top padding-bottom padding-left padding-right margin margin-top margin-bottom margin-left margin-right width min-width max-width height max-height white-space word-break overflow-wrap list-style-type';

    private const ICON_BASE = 'https://www.beyourlover.com/wp-content/uploads/2025/08/';
    private const ICON_NAMES = ['email-icon01.png','email-icon02.png','email-icon03.png','email-icon04.png','email-icon05.png','email-icon06.png','email-icon07.png'];
    private const LAYOUT_VALUES = [
        'display'=>['block','inline','inline-block','flex','inline-flex','table','table-row','table-cell'],
        'align-items'=>['center','start','end','flex-start','flex-end','baseline','stretch'],
        'align-self'=>['auto','center','start','end','flex-start','flex-end','baseline','stretch'],
        'justify-content'=>['center','start','end','flex-start','flex-end','space-between','space-around','space-evenly'],
        'flex-direction'=>['row','row-reverse','column','column-reverse'],
        'flex-wrap'=>['nowrap','wrap','wrap-reverse'],
    ];

    /** The old Tencent template used http. Normalize only the seven exact public assets. */
    private function icon(string $src): ?string
    {
        foreach(self::ICON_NAMES as $name) {
            $url=self::ICON_BASE.$name;
            if($src===$url||$src==='http://'.substr($url,8))return $url;
        }
        return null;
    }

    private function signatureLayout(string $key,string $value):bool
    {
        $v=strtolower($value);
        if(isset(self::LAYOUT_VALUES[$key]))return in_array($v,self::LAYOUT_VALUES[$key],true);
        if(in_array($key,['gap','row-gap','column-gap'],true))
            return (bool)preg_match('~^(?:0|[0-9]{1,3}(?:\\.[0-9]{1,2})?(?:px|pt|em|rem|%))(?: (?:0|[0-9]{1,3}(?:\\.[0-9]{1,2})?(?:px|pt|em|rem|%)))?$~D',$v);
        if(in_array($key,['flex-grow','flex-shrink'],true))
            return (bool)preg_match('~^[0-9]{1,2}(?:\\.[0-9]{1,3})?$~D',$v);
        if($key==='flex-basis')return in_array($v,['auto','content','0'],true)||(bool)preg_match('~^[0-9]{1,3}(?:\\.[0-9]{1,2})?(?:px|pt|em|rem|%)$~D',$v);
        if($key==='flex')return in_array($v,['auto','none','initial'],true)||(bool)preg_match('~^[0-9]{1,2}(?:\\.[0-9]{1,3})?(?: [0-9]{1,2}(?:\\.[0-9]{1,3})?)?(?: (?:auto|0|[0-9]{1,3}(?:\\.[0-9]{1,2})?(?:px|pt|em|rem|%)))?$~D',$v);
        return false;
    }

    private function esc(string $text): string
    {
        return htmlspecialchars($text, ENT_QUOTES | ENT_SUBSTITUTE | ENT_HTML5, 'UTF-8');
    }

    private function style(string $value): string
    {
        $out = [];
        foreach (explode(';', substr($value,0,16384)) as $item) {
            $parts = explode(':',$item,2);
            if (count($parts)!==2) continue;
            [$key,$val] = [strtolower(trim($parts[0])),trim($parts[1])];
            if ((in_array($key,explode(' ',self::PROPS),true)||$this->signatureLayout($key,$val)) && strlen($val)<=300
                && preg_match("~^[a-zA-Z0-9 #.,%()'\\-/+]*$~D",$val)
                && ! preg_match('~url|expression|image|javascript|@|\\\\~i',$val)) $out[]=$key.':'.$val;
        }
        return implode(';',$out);
    }

    private function href(string $value): bool
    {
        if (strlen($value)>2048 || preg_match('~[\\x00-\\x20\\x7f\\\\\\s]~u',$value)) return false;
        $u=parse_url($value);
        return is_array($u) && in_array(strtolower($u['scheme']??''),['http','https'],true)
            && !empty($u['host']) && !isset($u['user']) && !isset($u['pass']);
    }

    /** Visit only DOM text/element nodes, serializing a matching strict subset. */
    private function render(DOMNode $node, int $depth, int &$count, string &$plain): string
    {
        if ($depth>64 || ++$count>700) throw new InvalidArgumentException('签名结构过于复杂。');
        if ($node->nodeType===XML_TEXT_NODE) {
            $plain.=$node->nodeValue;
            return $this->esc((string)$node->nodeValue);
        }
        if (! $node instanceof DOMElement) return '';
        $tag=strtolower($node->tagName);
        if (in_array($tag,self::DROP,true)) return '';
        $accepted=in_array($tag,self::TAGS,true);
        $attrs=[];
        if ($accepted) {
            if ($tag==='img') {
                $src=$this->icon($node->getAttribute('src'));
                if($src===null)return '';
                $attrs['src']=$src;
            }
            if ($tag==='a') {
                $href=$node->getAttribute('href');
                if ($this->href($href)) $attrs['href']=$href; else $tag='span';
            }
            foreach (['title','alt'] as $name) if ($node->hasAttribute($name)) $attrs[$name]=mb_substr($node->getAttribute($name),0,512);
            foreach (['width','height','border','colspan','rowspan','cellspacing','cellpadding'] as $name) {
                $v=$node->getAttribute($name);if(preg_match('/^[0-9]{1,4}%?$/D',$v))$attrs[$name]=$v;
            }
            foreach (['align','valign'] as $name) {
                $v=strtolower($node->getAttribute($name));if(in_array($v,['left','right','center','justify','top','middle','bottom','baseline'],true))$attrs[$name]=$v;
            }
            foreach (['bgcolor','color','face','size'] as $name) {
                $v=$node->getAttribute($name);if($v!==''&&strlen($v)<=128&&preg_match("~^[a-zA-Z0-9 #.,%()'\\-/+]*$~D",$v))$attrs[$name]=$v;
            }
            $style=$this->style($node->getAttribute('style'));if($style!=='')$attrs['style']=$style;
        }
        $body='';
        foreach($node->childNodes as $child)$body.=$this->render($child,$depth+1,$count,$plain);
        if(in_array($tag,self::BLOCK,true))$plain.="\n";
        if(!$accepted)return $body;
        $attributes='';foreach($attrs as $k=>$v)$attributes.=' '.$k.'="'.$this->esc($v).'"';
        return '<'.$tag.$attributes.'>'.(in_array($tag,self::VOID,true)?'':$body.'</'.$tag.'>');
    }

    public function canonical(string $html, string $text=''): array
    {
        if(strlen($html)>32000 || strlen($text)>8000 || str_contains($html,"\0") || str_contains($text,"\0"))throw new InvalidArgumentException('签名内容过长。');
        if(trim($html)==='') {
            $plain=trim($text);
            if($plain==='')return ['html'=>'','text'=>''];
            return ['html'=>'<div style="white-space:pre-wrap;overflow-wrap:anywhere">'.str_replace(["\r\n","\r","\n"],'<br>',$this->esc($plain)).'</div>','text'=>$plain];
        }
        $dom=new DOMDocument();
        $previous=libxml_use_internal_errors(true);
        try {
            if(!$dom->loadHTML('<!doctype html><html><head><meta charset="UTF-8"></head><body>'.$html.'</body></html>',LIBXML_NONET|LIBXML_NOERROR|LIBXML_NOWARNING))
                throw new InvalidArgumentException('签名格式无法读取。');
            $body=$dom->getElementsByTagName('body')->item(0);
            if(!$body)throw new InvalidArgumentException('签名格式无法读取。');
            $safe='';$plain='';$count=0;
            foreach($body->childNodes as $node)$safe.=$this->render($node,0,$count,$plain);
        } finally {libxml_clear_errors();libxml_use_internal_errors($previous);}
        $plain=trim((string)preg_replace("/\\n{3,}/","\n\n",$plain));
        if(trim($plain)==='')return ['html'=>'','text'=>''];
        if(trim($text)!=='')$plain=trim($text);
        if(strlen($safe)>16000||strlen($plain)>8000)throw new InvalidArgumentException('净化后的签名超过长度限制。');
        return ['html'=>$safe,'text'=>$plain];
    }
}

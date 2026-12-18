export type BlogEditorialDraft = { id:number; revision:string; source_url:string; target_host:string; provider:string; title:string; candidate_title:string; seo_title:string; slug:string; tags:string[]; category_ids:number[]; category_hint:string; has_cover:boolean; body_blocks?:BlogBodyBlock[] }
export type BlogBodyBlock = {id:number;kind:'text'|'h2'|'heading'|'list'|'image';text:string;preview_html:string;section:string;image:string|null;alt:string;link:string}
export type BlogBodyEdits = {excluded:number[];images:Record<string,{alt?:string;link?:string}>}
export type BlogReviewCategory = {id:number; name:string; label?:string; slug:string; parent:number}

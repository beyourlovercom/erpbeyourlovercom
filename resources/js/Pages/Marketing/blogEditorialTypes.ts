export type BlogEditorialDraft = { id:number; revision:string; source_url:string; target_host:string; provider:string; title:string; candidate_title:string; seo_title:string; slug:string; tags:string[]; category_ids:number[]; category_hint:string; has_cover:boolean }
export type BlogReviewCategory = {id:number; name:string; label?:string; slug:string; parent:number}

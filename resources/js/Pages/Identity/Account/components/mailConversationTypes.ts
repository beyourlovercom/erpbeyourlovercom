export type ConversationCard = {
    id:string; folder:'inbox'|'sent'; subject?:string; from?:string; to?:string; date_header?:string;
    sort_at?:number; time_source?:"date_header"|"provider_internaldate"|"unknown"; files?:number; unread?:boolean|null; reply_accepted_at?:number|null;
    forward_accepted_at?:number|null; send_pending?:boolean; send_failed?:boolean;
    job_id?:string; accepted_at?:number; source_id?:string;
    orders?:{id:number;number:string}[]; relation?:string[]; origin?:'search';
}
export type ConversationBody = {text?:string|null;body_html?:string|null;attachments?:{part:number;name:string}[];from?:string;to?:string;subject?:string;reply_all_addresses?:string[];reply_target?:string|null}

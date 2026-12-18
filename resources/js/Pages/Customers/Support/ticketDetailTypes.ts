type Item={id:number;sku:string;name:string;quantity:number}
type Order={id:number;number:string;role:string|null;origin_id:number|null;shipment_id?:number|null;warehouse:string|null;carrier:string|null;tracking:string|null;items:Item[]}
type Diagnosis={id:number;category:string;symptom:string;root_cause:string|null;responsibility:string;evidence_reference:string|null;order_item_id:number|null;verified_defective_units?:number|null;created_at:string}
export type TicketMailTimelineData = {
    total: number
    entries: { id: string; subject: string | null; receivedAt: number; direction: string }[]
}
export type TicketDetailProps={ticket:{id:number;number:string;subject:string;description:string|null;status:string;priority:string;assigned_user_id:number|null;customer_name:string|null;customer_id?:number|null};orders:Order[];diagnoses:Diagnosis[];notes:{id:number;body:string;recorded_by:number;created_at:string}[];categories:string[];responsibilities:string[];users:{id:number;name:string}[];canOperate:boolean;compact?:boolean;mailTimeline?:TicketMailTimelineData|null;simpleOperationsEnabled?:boolean;canRegisterLostParcel?:boolean}

import type { Ticket } from './api'
import type { DocumentSignature, ITDocument } from './documents'
import { ASSET_COMPANY_NAMES, DEFAULT_COMPANY_NAME, ticketCompany } from './companies'

/** Letterhead (name + logo) follows the company the e-mail is requested for, not the company the requester logged in with. */
const EMAIL_COMPANY_LETTERHEAD:Record<string,string>={ats:DEFAULT_COMPANY_NAME,ats_information:DEFAULT_COMPANY_NAME,ats_innovation:ASSET_COMPANY_NAMES.INNO,ats_hydrovia:ASSET_COMPANY_NAMES.HYDRO}

/** Requesters sometimes type a full address; only bare names get the company domain. */
export const emailAddress=(name:string)=>name.includes('@')?name:`${name}@atthasan.com`

/** FM-IT-009 print of an e-mail request ticket; only signatures actually recorded on the ticket are shown. */
export function emailPrintDocument(ticket:Ticket):ITDocument {
  const d=ticket.details
  const text=(key:string)=>typeof d[key]==='string'&&d[key]?d[key] as string:null
  const signatures:DocumentSignature[]=[]
  const add=(role:string,name:string|null|undefined,image:string|null|undefined,date:string|null|undefined,status:string,person:{employee_id?:number|null;admin_id?:number|null}={},note:string|null=null)=>{
    if(!name&&!image)return
    const def=ticket.print_form?.roles.find(r=>r.key===role)
    signatures.push({id:signatures.length+1,role_key:role,role_label:def?.label||role,phase:def?.phase||'request',sequence_no:signatures.length+1,employee_id:person.employee_id||null,admin_id:person.admin_id||null,signer_name:name||'',signer_email:null,status,mail_status:'pending',mail_error:null,expires_at:null,signature_data:image||null,signed_at:date||null,decision_note:note})
  }
  add('requester',ticket.requester_signature?.requester_name||ticket.requester_name,ticket.requester_signature?.signature_data,ticket.requester_signature?.signed_at,ticket.requester_signature?'approved':'waiting')
  // หัวหน้าแผนก slot = the head/approver chosen on the request; ผู้จัดการฝ่าย = optional sign-off IT requests (blank = hand-signed).
  const head=ticket.approval
  add('head',head?.approver_name||text('approver_name'),head?.signature_data,head?.signed_at,head?.status||'waiting',{employee_id:head?.employee_id},head?.decision_note||null)
  const manager=ticket.email_manager_approval
  if(manager)add('manager',manager.approver_name,manager.signature_data,manager.signed_at,manager.status,{employee_id:manager.employee_id},manager.decision_note||null)
  add('it',ticket.it_signature?.signer_name,ticket.it_signature?.signature_data,ticket.it_signature?.signed_at,ticket.it_signature?'approved':'waiting',{admin_id:ticket.it_signature?.admin_id})
  const director=ticket.completion_approval
  if(director&&ticket.completion_approval_current)add('director',director.approver_name,director.signature_data,director.signed_at,director.status,{employee_id:director.employee_id},director.decision_note||null)
  const email=text('desired_email')
  return {
    id:ticket.id,document_no:ticket.ticket_no,form_code:'FM-IT-009',title:'แบบฟอร์มขอใช้ E-mail บริษัท',document_date:ticket.created_at.slice(0,10),company:EMAIL_COMPANY_LETTERHEAD[text('company')||'']??ticketCompany(d)?.name??DEFAULT_COMPANY_NAME,
    status:ticket.status==='done'?'approved':'draft',version:1,source_note:null,updated_at:ticket.updated_at,logs:[],signatures,
    data:{fields:{name_th:text('name_th'),name_en:text('name_en'),position:text('position'),department:ticket.requester_dept,email_company:text('company'),desired_email:email?emailAddress(email):null,purpose:ticket.description,assigned_email:ticket.email_result?.assigned_email||null,email_created:ticket.email_result?.created?'yes':'no',result_images:ticket.email_result?.images||[],result:ticket.resolution},rows:[],signers:{}},
  }
}

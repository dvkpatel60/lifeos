import { shallowRef } from 'vue'

type AiChoice = {provider:string;baseUrl:string;model:string;hasKey:boolean}
export type AiConnection = AiChoice & {id:number;active:boolean;limit?:number|null;spent?:number}
export type AiModel = {id:string;name:string;free?:boolean}
export type AiFeature = 'chat'|'mail'|'finance'|'planner'
/** limited: a limit of the feature or its provider applies. price: what the owner entered, in USD per million tokens. */
export type AiFeatureChoice = AiChoice & {connection:number|null;custom:boolean;enabled:boolean;limit:number|null;spent:number;limited:boolean
  price:{input:number;output:number}|null;state:'off'|'no_provider'|'needs_price'|'no_price'|'limit'|'ready'}
/** The provider in use, every connected one, and what each feature uses. */
export type AiConfig = AiChoice & {csrf:string;providers:{id:string;name:string}[];connections?:AiConnection[];features?:Record<AiFeature,AiFeatureChoice>;planner?:{research:boolean;region:string;stores?:string[];records?:boolean}
  /** Whether the planner that comes with LifeOS is at work. manual: this installation has none. */
  plannerPresence?:'manual'|'off'|'starting'|'running'|'stopped'}
export const aiConfig = shallowRef<AiConfig>()
export const OPENROUTER = 'https://openrouter.ai/api/v1'
/** What a feature uses: its own choice, or the provider in use. */
export function featureAi(feature:AiFeature):(AiChoice&Partial<AiFeatureChoice>)|undefined {
  return aiConfig.value?.features?.[feature] ?? aiConfig.value
}
/** OpenRouter marks its free models in their names. Their providers may keep what is sent. */
export const isFreeModel = (model?:string) => /(:|\/)free$/.test(model ?? '')
/** Switched on, with a model to use. */
export function featureOn(feature:AiFeature):boolean {
  const use=featureAi(feature)
  return !!use?.model && use.enabled!==false
}
export function money(amount:number):string {
  const {lifeOsI18n}=window as unknown as {lifeOsI18n?:{locale?():string}}
  return new Intl.NumberFormat(lifeOsI18n?.locale?.(),{style:'currency',currency:'USD'}).format(amount)
}
export function connectionName(connection:{provider:string;baseUrl:string}):string {
  if(connection.baseUrl===OPENROUTER)return 'OpenRouter'
  if(connection.provider==='openai_compatible')return connection.baseUrl.replace(/^https?:\/\//,'').split('/')[0]
  return aiConfig.value?.providers.find(p=>p.id===connection.provider)?.name??connection.provider
}
/** Rejects with the server's explanation, or an empty message when there is none. */
export async function postAi<T>(body:object,signal:AbortSignal):Promise<T> {
  const response=await fetch('/finance-analysis.php',{method:'POST',cache:'no-store',redirect:'error',signal,
    headers:{'Content-Type':'application/json','X-CSRF-Token':aiConfig.value?.csrf??''},body:JSON.stringify(body)})
    .catch(()=>{throw Error('')})
  const data=await response.json().catch(()=>({}))
  if(!response.ok)throw Error(typeof data.error?.message==='string'?data.error.message:'')
  return data
}
let version = 0
export function updateAi(config?:AiConfig) {
  version++
  aiConfig.value=config
}
let pending:Promise<void>|undefined
export function loadAi() {
  return pending ??= readSettings().finally(()=>{pending=undefined})
}
async function readSettings() {
  const id=++version
  try {
    const response=await fetch('/finance-analysis.php',{cache:'no-store',redirect:'error',headers:{Accept:'application/json'}})
    if(!response.ok)throw Error()
    const data=await response.json()
    if(!data.csrf || typeof data.model!=='string' || typeof data.baseUrl!=='string' || typeof data.provider!=='string' || !Array.isArray(data.providers))throw Error()
    // Finance clears its suggestions when this changes, so an identical answer keeps the old object.
    if(id===version && JSON.stringify(aiConfig.value)!==JSON.stringify(data))aiConfig.value=data
  } catch {
    if(id===version)aiConfig.value=undefined
  }
}

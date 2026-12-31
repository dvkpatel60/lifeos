import { shallowRef } from 'vue'

type AiChoice = {provider:string;baseUrl:string;model:string;hasKey:boolean}
export type AiConnection = AiChoice & {id:number;active:boolean}
export type AiModel = {id:string;name:string;free?:boolean}
/** The provider in use, plus every connected one. */
export type AiConfig = AiChoice & {csrf:string;providers:{id:string;name:string}[];connections?:AiConnection[]}
export const aiConfig = shallowRef<AiConfig>()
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

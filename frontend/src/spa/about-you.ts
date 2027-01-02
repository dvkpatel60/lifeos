/** What the user wrote about their situation, per part of life. */
export type AboutLine = {text:string; private:boolean}
export type AboutPart = {better:string; lines:AboutLine[]}
export type About = Record<string,AboutPart>
type Change = {action:'save'; dimension_id:string; better:string; lines:AboutLine[]}|{action:'remember'; todo_id:string; text:string}

export async function requestAbout(change?:Change, signal?:AbortSignal):Promise<About> {
  const headers:Record<string,string> = {Accept:'application/json'}
  if (change) Object.assign(headers,{'Content-Type':'application/json','X-CSRF-Token':await (window as unknown as {appStorage:{csrfToken():Promise<string>}}).appStorage.csrfToken()})
  const response = await fetch('/about-you.php',{cache:'no-store',signal,headers,...(change && {method:'POST',body:JSON.stringify(change)})})
  const data = response.ok ? (await response.json())?.data : null
  if (!data) throw new Error('About you unavailable')
  return data
}

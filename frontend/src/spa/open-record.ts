import { shallowRef } from 'vue'

/** The record open on screen, so that "this" means something in the chat. The server looks up the rest. */
export const openRecord = shallowRef<{page:string; id:string}|null>(null)

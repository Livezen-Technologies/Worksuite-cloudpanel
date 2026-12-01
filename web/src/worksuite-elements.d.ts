// WorkSuite UI custom elements (public/worksuite-ui/worksuite-ui.iife.js). Attributes are strings; JSON for lists.
import type { DetailedHTMLProps, HTMLAttributes } from 'react'

type WsElement<A> = DetailedHTMLProps<HTMLAttributes<HTMLElement>, HTMLElement> & A

declare module 'react' {
  // eslint-disable-next-line @typescript-eslint/no-namespace
  namespace JSX {
    interface IntrinsicElements {
      'ws-app-header': WsElement<{ 'app-name'?: string; home?: string; 'quick-actions'?: string; 'no-search'?: boolean | ''; 'nav-toggle'?: boolean | ''; 'notification-settings'?: string; static?: boolean | '' }>
      'ws-app-sidebar': WsElement<{ nav?: string; active?: string }>
      'ws-app-launcher': WsElement<object>
    }
  }
}

import { StrictMode } from 'react'
import { createRoot } from 'react-dom/client'
import './index.css'
import { App } from './App'
import { mirrorDarkClassToDataTheme } from './lib/wsTheme'

mirrorDarkClassToDataTheme()

createRoot(document.getElementById('root')!).render(<StrictMode><App /></StrictMode>)

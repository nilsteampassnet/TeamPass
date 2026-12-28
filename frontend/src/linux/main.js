import './main.css'
import App from './App.vue'
import { createLinuxFlow, createLinuxState } from './flow.js'
import { startPage } from '../shared/start.js'

startPage(App, createLinuxState, createLinuxFlow, () => ({ env: { wait: delay => new Promise(resolve => window.setTimeout(resolve, delay)) } }))

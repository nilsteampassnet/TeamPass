import './main.css'
import App from './App.vue'
import { createRenewalFlow, createRenewalState } from './flow.js'
import { startPage } from '../shared/start.js'

const { flow } = startPage(App, createRenewalState, createRenewalFlow)

// Shown again by the back button as it was: a password may have been renewed meanwhile
window.addEventListener('pageshow', event => {
  if (event.persisted) {
    flow.load()
  }
})

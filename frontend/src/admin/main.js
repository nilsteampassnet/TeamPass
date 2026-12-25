import './main.css'
import App from './App.vue'
import { createPilotFlow, createPilotState } from './flow.js'
import { startPage } from '../shared/start.js'

const { flow } = startPage(App, createPilotState, createPilotFlow)

// Shown again by the back button as it was: a decision may have been settled on another page
window.addEventListener('pageshow', event => {
  if (event.persisted) {
    flow.load()
  }
})

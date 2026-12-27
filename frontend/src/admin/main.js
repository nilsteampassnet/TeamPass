import './main.css'
import App from './App.vue'
import { createPilotFlow, createPilotState } from './flow.js'
import { postForm } from '../shared/server.js'
import { startPage } from '../shared/start.js'
import { sendFile } from '../shared/upload.js'

const { flow } = startPage(App, createPilotState, createPilotFlow, () => ({
  env: { sendFile: (file, name, fields) => sendFile(postForm, file, name, fields, () => {}, () => true, 'sources/upload.files.php') }
}))

// Shown again by the back button as it was: a decision may have been settled on another page
window.addEventListener('pageshow', event => {
  if (event.persisted) {
    flow.load()
  }
})

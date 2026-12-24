import './main.css'
import App from './App.vue'
import { createExportFlow, createExportState } from './flow.js'
import { saveFile } from '../shared/download.js'
import { createMeasure } from '../shared/measure.js'
import { randomString } from '../shared/random.js'
import { startPage } from '../shared/start.js'

startPage(App, createExportState, createExportFlow, config => {
  const strength = createMeasure(config.strengthScript)
  return {
    env: {
      loadMeasure: strength.load,
      measure: strength.measure,
      randomString,
      saveFile,
      toBytes: base64 => Uint8Array.from(atob(base64), character => character.charCodeAt(0))
    },
    props: { strength }
  }
})

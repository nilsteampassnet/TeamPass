import './main.css'
import App from './App.vue'
import { createImportFlow, createImportState } from './flow.js'
import { randomString } from '../shared/random.js'
import { postForm } from '../shared/server.js'
import { startPage } from '../shared/start.js'
import { sizeText } from '../shared/text.js'
import { sendFile } from '../shared/upload.js'

startPage(App, createImportState, createImportFlow, () => ({
  env: {
    sizeText,
    // Its pieces are put together under this name on the server: two users may send the same file
    sendFile: (file, fields) => sendFile(
      postForm, file, `${randomString(24)}.${file.name.split('.').pop().toLowerCase()}`, fields, () => {}, () => true, 'sources/upload.files.php'
    )
  }
}))

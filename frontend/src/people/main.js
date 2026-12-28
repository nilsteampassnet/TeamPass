import './main.css'
import App from './App.vue'
import { createPeopleFlow, createPeopleState } from './flow.js'
import { startPage } from '../shared/start.js'

startPage(App, createPeopleState, createPeopleFlow)

import type { Theme } from 'vitepress'
import DefaultTheme from 'vitepress/theme-without-fonts'
import '@fontsource-variable/dm-sans/index.css'
import '@fontsource-variable/domine/index.css'
import '@fontsource-variable/jetbrains-mono/index.css'
import './style.css'
import Home from './components/Home.vue'
import Screenshot from './components/Screenshot.vue'
import SyncFlow from './components/SyncFlow.vue'

export default {
  extends: DefaultTheme,
  enhanceApp({ app }) {
    app.component('Home', Home)
    app.component('Screenshot', Screenshot)
    app.component('SyncFlow', SyncFlow)
  },
} satisfies Theme

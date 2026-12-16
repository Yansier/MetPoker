import { createApp } from 'vue'
import { createPinia } from 'pinia'
import { createRouter, createWebHistory } from 'vue-router'
import App from './App.vue'
import AuthView from './views/AuthView.vue'
import LobbyView from './views/LobbyView.vue'
import RoomView from './views/RoomView.vue'
import { playable, useIdentity } from './stores/identity'
import { listenForSessionChanges } from './stores/sessionEvents'
import './styles/main.css'

const app = createApp(App)
const pinia = createPinia()
app.use(pinia)
const identity = useIdentity(pinia)
listenForSessionChanges(() => { void identity.refresh().catch(() => {}) })
const router = createRouter({
  history: createWebHistory(),
  routes: [
    { path: '/', name: 'lobby', component: LobbyView, meta: { play: true } },
    { path: '/login', name: 'login', component: AuthView },
    { path: '/rooms/:id', name: 'room', component: RoomView, meta: { play: true } },
    { path: '/profile/hands/:handId', name: 'profile-hand', component: () => import('./views/ProfileView.vue'), meta: { play: true } },
    { path: '/profile/:section?', name: 'profile', component: () => import('./views/ProfileView.vue'), meta: { play: true } },
    { path: '/admin/:section?', name: 'admin', component: () => import('./views/AdminView.vue'), meta: { play: true } },
    { path: '/:pathMatch(.*)*', redirect: '/' },
  ],
})
router.beforeEach(async to => {
  if (!identity.checked) {
    try { await identity.refresh() } catch { /* Views can retry when the local service returns. */ }
  }
  if (to.meta.play && !playable(identity.current)) {
    return { name: 'login', query: { next: to.fullPath } }
  }
  if (to.name === 'login' && playable(identity.current)) return { name: 'lobby' }
})
app.use(router)
app.mount('#app')

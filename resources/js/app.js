import { createApp } from 'vue';
import VueCookies from 'vue-cookies';
import 'plyr/dist/plyr.css';
import App from './views/App.vue';

createApp(App)
    .use(VueCookies)
    .mount('#app');

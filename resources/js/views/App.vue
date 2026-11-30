<template>
  <div :class="['page', {'mobile-device': isMobile.any}]">
    <div :class="['radio-play-button', {'hide': startedRadio, 'shrink': startedRadio}]" @click="startRadio">
      <div class="description"></div>
      <i class="fas fa-play fa-6x"></i>
    </div>

    <div id="info" :class="{'show-mostly': Object.keys(currentTrack).length !== 0, 'hide': collapsedInfoBox == 1}">
      <div class="flip-card" :class="{'flipped': flippedInfoBox}">
        <div class="flip-card-inner">
          <div class="flip-card-back">
            <component :is="settingsComponent" :settings="settings"></component>
          </div>
          <div class="flip-card-front">
            <div class="radio-container radio-tracks">
              <div class="radio-contents">
                <div class="radio-options">
                  <i class="fas fa-minus hidebox" @click="collapsedInfoBox = 1"></i>
                  <i class="fas fa-cog settings" @click="toggleSettings" v-if="!selectedType"></i>
                </div>
                <CurrentTrack v-if="Object.keys(currentTrack).length !== 0" :track="currentTrack.track_name" :artist="currentTrack.artist_name" :image="currentTrack.artist_image_url" :url="currentTrack.artist_url"></CurrentTrack>
                <Admin v-if="isAdmin == 1 && Object.keys(currentTrack).length !== 0" :currentTrack="currentTrack"></Admin>
                <PreviousTracks v-if="previousTracks.length > 0"></PreviousTracks>
              </div>
            </div>
          </div>
        </div>
      </div>
    </div>

    <div id="player-box" :class="['site', {'show': Object.keys(currentTrack).length !== 0, 'slow': Object.keys(currentTrack).length !== 0}]">
      <div id="player-container" :class="{'unblur': collapsedInfoBox == 1}">
        <div id="blank-overlay" :class="{'background-transparent': collapsedInfoBox == 1}"></div>
        <div id="player-overlay">
          <!-- The players create their own iframes in these, so Vue must not render anything inside them. -->
          <div class="soundcloud-player sc-player" v-show="sourceType == 'soundcloud'" ref="soundcloud"></div>
          <div class="youtube-player" v-show="sourceType == 'youtube'">
            <div ref="youtube"></div>
          </div>
        </div>
      </div>
    </div>

    <div class="footer">
      <div :class="{'hide': collapsedInfoBox || loading || isMobile.any}">
        Leave this window open to continue listening
      </div>
      <div id="collapsed-track-playing" :class="{'show': collapsedInfoBox}" @click="collapsedInfoBox = 0">
        <i class="expand fas fa-angle-up"></i>
        <div class="track-container">
          <CurrentTrack v-if="collapsedInfoBox" :track="currentTrack.track_name" :artist="currentTrack.artist_name" :image="currentTrack.artist_image_url" url="#"></CurrentTrack>
        </div>
      </div>
    </div>

    <div :class="['loading', {'show': loading}]">
      <i class="loading-icon fas fa-spinner fa-pulse fa-10x"></i>
      <div class="loading-text">
        {{ loadingText }}
      </div>
    </div>
  </div>
</template>

<script>
import axios from 'axios';
import Plyr from 'plyr';
import isMobile from 'ismobilejs';
import CurrentTrack from './CurrentTrack.vue';
import PreviousTracks from './PreviousTracks.vue';
import SettingsChristian from './SettingsChristian.vue';
import SettingsChristmasPiano from './SettingsChristmasPiano.vue';
import SettingsEpicMusic from './SettingsEpicMusic.vue';
import SettingsMetal from './SettingsMetal.vue';
import SettingsPiano from './SettingsPiano.vue';
import Admin from './Admin.vue';
import AdminPiano from './AdminPiano.vue';
import AdminChristmasPiano from './AdminChristmasPiano.vue';
import { RadioStation } from '../radio/station.mjs';
import { createYouTubePlayer } from '../radio/youtube-player.mjs';
import { createSoundCloudPlayer } from '../radio/soundcloud-player.mjs';
import { createSourcePlayer } from '../radio/source-player.mjs';

const STATUS_TEXT = {
  'loading': 'Loading station',
  'loading-track': 'Loading track',
  'buffering': 'Buffering',
  'error': 'Couldn\'t reach the station. Retrying…',
  'empty': 'Nothing is scheduled right now. Retrying…',
  'unavailable': 'This track is unavailable. The next one starts on schedule.',
};

export default {
  name: 'App',
  components: { CurrentTrack, PreviousTracks, SettingsChristian, SettingsChristmasPiano, SettingsEpicMusic, SettingsMetal, SettingsPiano, Admin, AdminPiano, AdminChristmasPiano },
  data() {
    return {
      selectedType: selectedType,
      selectedId: selectedId,
      nextTracks: [],
      previousTracks: [],
      currentSeconds: 0,
      baseVolume: 1.0,
      currentTrack: {},
      errors: [],
      isAdmin: allowAdmin,
      startedRadio: false,
      showWaveForm: true,
      collapsedInfoBox: false,
      flippedInfoBox: false,
      loading: false,
      loadingText: '',
      sourceType: '',
      adminComponent: adminComponent,
      settingsComponent: settingsComponent,
      isMobile: isMobile(window.navigator),
      settingsChanged: false,
      settings: {},
      waitingForMusic: false,
    };
  },
  created() {
    this.initializeSettings();
  },
  mounted() {
    // The station decides what plays and when (see resources/js/radio/station.mjs); this
    // component only connects it to the players (YouTube through Plyr, and SoundCloud's
    // widget) and the API.
    this.player = createSourcePlayer({
      youtube: (handlers) => createYouTubePlayer(this.$refs.youtube, handlers, Plyr),
      soundcloud: (handlers) => createSoundCloudPlayer(this.$refs.soundcloud, handlers, () => window.SC),
    }, {
      onReady: () => this.station.onReady(),
      onTimeUpdate: () => this.station.onTimeUpdate(),
      onEnded: () => this.station.onEnded(),
      onError: (code) => this.station.onError(code),
    }, (type) => {
      this.sourceType = type;
    });

    const player = this.player;
    this.station = new RadioStation({
      player: {
        load: (id, type) => player.load(id, type),
        play: () => player.play(),
        pause: () => player.pause(),
        seek: (position) => player.seek(position),
        currentTime: () => player.currentTime(),
        isPaused: () => player.isPaused(),
        setVolume: (volume) => player.setVolume(volume),
      },
      fetchSchedule: () => this.fetchSchedule(),
      reportFailure: (track) => this.reportFailure(track),
      onChange: (state) => this.stationChanged(state),
      options: { baseVolume: this.baseVolume },
    });

    if (this.isAdmin != 1) {
      this.isAdmin = this.$cookies.get('admin');
    }
  },
  beforeUnmount() {
    if (this.station) {
      this.station.stop();
    }
    if (this.player) {
      this.player.destroy();
    }
  },
  methods: {
    startRadio() {
      this.startedRadio = 1;
      if (this.station.started) {
        // Autoplay was blocked; this click lets the browser play.
        this.station.resume();
        return;
      }
      this.waitingForMusic = true;
      this.loadingText = STATUS_TEXT['loading'];
      this.loading = true;
      this.station.start();
    },
    toggleSettings() {
      this.flippedInfoBox = !this.flippedInfoBox;

      if (this.settingsChanged === true && !this.flippedInfoBox) {
        this.settingsChanged = false;
        this.showWaveForm = 0;
        this.waitingForMusic = true;
        this.loadingText = 'Changing station';
        this.loading = true;
        this.station.refresh();
      }
    },
    initializeSettings() {
      let cookies = this.$cookies.keys();
      for (let i = 0; i < cookies.length; i++) {
        if (cookies[i].length > 8 && cookies[i].substring(0, 8) == 'setting_') {
          this.settings[cookies[i].substring(8)] = this.$cookies.get(cookies[i]);
        }
      }
    },
    getSetting(setting, defaultValue) {
      let value = this.$cookies.get('setting_' + setting);
      if (typeof value == 'undefined' || value == null) {
        return defaultValue;
      }
      return JSON.parse(value);
    },
    updateSetting(event) {
      let value = event.target.value;
      this.$cookies.set('setting_' + event.target.name, JSON.stringify(value));
      this.settings[event.target.name] = value;
    },
    updateSettingByKey(key, value) {
      this.$cookies.set('setting_' + key, JSON.stringify(value));
      this.settings[key] = value;
    },
    fetchSchedule() {
      let params = {};
      if (this.selectedType == 'artist' || this.selectedType == 'album') {
        params = { selectedType: this.selectedType, selectedId: this.selectedId };
      } else {
        params = { settings: this.settings };
      }
      return axios({
        method: 'get',
        url: '/api/v1/track',
        params: params,
      }).then(response => response.data)
        .catch(e => {
          this.errors.push(`Error while retrieving tracks. Message: ${e.message}`);
          throw e;
        });
    },
    reportFailure(track) {
      axios({
        method: 'delete',
        url: '/api/v1/tracksource',
        params: { source_type: track.source_type || 'youtube', source_id: track.source_id || track.youtube_id },
      }).catch(() => {});
    },
    stationChanged(state) {
      this.currentTrack = state.currentTrack || {};
      this.nextTracks = state.nextTracks;
      this.previousTracks = state.previousTracks;
      const now = this.station ? this.station.now() : null;
      if (now !== null) {
        this.currentSeconds = now;
      }

      if (state.status === 'playing') {
        this.waitingForMusic = false;
        this.loading = false;
        this.showWaveForm = 1;
      } else if (state.status === 'blocked') {
        // Show the play button again so the listener can start playback.
        this.startedRadio = false;
        this.loading = false;
      } else if (STATUS_TEXT[state.status] && (this.waitingForMusic || state.status === 'unavailable' || state.status === 'error')) {
        this.loadingText = STATUS_TEXT[state.status];
        this.loading = state.status !== 'unavailable';
      }
    },
  },
};
</script>

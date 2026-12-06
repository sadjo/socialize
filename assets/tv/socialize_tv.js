/*
 * Diaporama sur un téléviseur (prototype) : écran d'attente (code) et lecteur piloté depuis le téléphone.
 *
 * Les navigateurs des téléviseurs sont souvent anciens (Opera TV sur Chrome 49, par exemple) : ce fichier est un
 * script classique en ES5 (ni module, ni async, ni classe, ni fetch), indépendant de l'application (Stimulus).
 * Sur ces navigateurs, un son ou une vidéo ne démarre qu'après une touche de la télécommande : la touche OK du
 * lancement « débloque » une fois pour toutes les lecteurs, réutilisés ensuite pour toutes les diapositives.
 */
(function () {
    'use strict';

    var POLL_PAIR = 2000;
    var POLL_COMMANDS = 1000;
    var REPORT_EVERY = 3000;
    var READY_TIMEOUT = 12000;
    var KEN_BURNS = 1.08;
    var MONTHS = ['janvier', 'février', 'mars', 'avril', 'mai', 'juin', 'juillet', 'août', 'septembre', 'octobre', 'novembre', 'décembre'];

    function $(id) { return document.getElementById(id); }

    function request(method, url, body, done) {
        var xhr = new XMLHttpRequest();
        xhr.open(method, url + (method === 'GET' ? (url.indexOf('?') < 0 ? '?' : '&') + 't=' + Date.now() : ''), true);
        xhr.onreadystatechange = function () {
            if (xhr.readyState !== 4) return;
            var json = null;
            try { json = JSON.parse(xhr.responseText); } catch (e) { json = null; }
            if (done) done(xhr.status, json);
        };
        if (body !== null) xhr.setRequestHeader('Content-Type', 'application/json');
        xhr.send(body === null ? null : JSON.stringify(body));
    }

    function play(media) {
        try {
            var promise = media.play();
            if (promise && promise.catch) promise.catch(function () {});
        } catch (e) { /* lecteur pas prêt */ }
    }

    /* ---------- Écran d'attente ---------- */

    function pair(root) {
        var status = root.getAttribute('data-status');
        var target = root.getAttribute('data-play');
        function poll() {
            request('GET', status, null, function (code, json) {
                if (json && json.status === 'paired') {
                    $('tv-wait').textContent = 'Diaporama reçu : ouverture…';
                    window.location.replace(target);
                    return;
                }
                if (json && json.status === 'gone') {
                    window.location.reload();
                    return;
                }
                setTimeout(poll, POLL_PAIR);
            });
        }
        poll();
    }

    /* ---------- Lecteur ---------- */

    function Player(root) {
        this.root = root;
        this.data = JSON.parse(root.getAttribute('data-slideshow'));
        this.slides = this.data.slides || [];
        this.commandsUrl = root.getAttribute('data-commands');
        this.stateUrl = root.getAttribute('data-state');
        this.home = root.getAttribute('data-home');
        this.crossfade = this.data.crossfade || 1.2;
        this.edgeFade = this.data.edgeFade || 2;
        this.index = -1;
        this.started = false;
        this.playing = false;
        this.paused = false;
        this.ended = false;
        this.muted = false;
        this.unlocked = false;
        this.seq = 0;
        this.token = 0;
        this.reportedAt = 0;
        this.layers = [this.layer($('tv-a')), this.layer($('tv-b'))];
        this.front = 0;
        this.music = $('tv-music');
        this.postMusic = $('tv-post-music');
        this.postMusicSrc = null;
        this.volumes = { music: 0, post: 0 };
        if (this.data.fill) root.className += ' fill';
        this.bind();
        this.poll();
        $('tv-go').focus();
    }

    Player.prototype.layer = function (element) {
        return {
            element: element,
            backdrop: element.querySelector('.tv-backdrop'),
            image: element.querySelector('img.tv-media'),
            video: element.querySelector('video.tv-media'),
            index: -1,
            ready: false,
            ok: false,
            waiters: [],
        };
    };

    Player.prototype.bind = function () {
        var self = this;
        $('tv-go').addEventListener('click', function () { self.start(); });
        $('tv-again').addEventListener('click', function () { self.start(); });
        document.addEventListener('keydown', function (event) {
            var key = event.keyCode;
            if (key === 13 || key === 179 || key === 415 || key === 19) { // OK, lecture/pause
                if (!self.playing) return; // les boutons de l'écran reçoivent OK
                event.preventDefault();
                self.togglePause();
            } else if (key === 39 || key === 417) { event.preventDefault(); self.next(); }
            else if (key === 37 || key === 412) { event.preventDefault(); self.prev(); }
        });
        this.layers.forEach(function (layer) {
            layer.video.addEventListener('ended', function () {
                if (self.layers[self.front] === layer && self.playing && !self.paused) self.advance(1);
            });
        });
        setInterval(function () { self.tick(); }, 100);
    };

    /* Touche OK : débloque les lecteurs (son, vidéos), puis fondu depuis le noir. */
    Player.prototype.unlock = function () {
        if (this.unlocked) return;
        this.unlocked = true;
        var media = [this.music, this.postMusic, this.layers[0].video, this.layers[1].video];
        media.forEach(function (element) {
            element.muted = true;
            play(element);
            element.pause();
            element.muted = false;
        });
        if (this.data.music) {
            this.music.src = this.data.music.src;
            this.music.loop = true;
            this.music.volume = 0;
            var start = this.data.music.start || 0;
            var music = this.music;
            music.addEventListener('loadedmetadata', function () { try { music.currentTime = start; } catch (e) { /* ignoré */ } });
        }
    };

    Player.prototype.start = function () {
        if (this.slides.length === 0) return;
        this.unlock();
        $('tv-start').style.display = 'none';
        $('tv-end').style.display = 'none';
        this.started = true;
        this.ended = false;
        this.playing = true;
        this.paused = false;
        this.root.className = this.root.className.replace(/ paused/g, '');
        if (this.data.music) play(this.music);
        this.show(0, true);
        this.report();
    };

    Player.prototype.finish = function () {
        if (!this.playing) return;
        var self = this;
        this.playing = false;
        ++this.token;
        $('tv-black').style.opacity = '1';
        this.volumes.music = 0;
        this.volumes.post = 0;
        setTimeout(function () {
            self.layers.forEach(function (layer) { layer.video.pause(); });
            self.music.pause();
            self.postMusic.pause();
            self.ended = true;
            $('tv-caption').style.display = 'none';
            $('tv-end').style.display = '';
            $('tv-again').focus();
            self.report();
        }, this.edgeFade * 1000);
        this.report();
    };

    Player.prototype.advance = function (step) {
        var next = this.index + step;
        if (next >= this.slides.length) {
            if (this.data.loop) return this.show(0, false);
            return this.finish();
        }
        this.show(Math.max(0, next), false);
    };

    Player.prototype.next = function () { if (this.playing) { this.advance(1); this.flash(); } };
    Player.prototype.prev = function () { if (this.playing) { this.advance(-1); this.flash(); } };

    Player.prototype.togglePause = function () {
        if (!this.playing) return;
        this.paused = !this.paused;
        var video = this.layers[this.front].video;
        if (this.paused) {
            this.root.className += ' paused';
            if (this.current() && this.current().type === 'video') video.pause();
            this.music.pause();
            this.postMusic.pause();
        } else {
            this.root.className = this.root.className.replace(/ paused/g, '');
            if (this.current() && this.current().type === 'video') play(video);
            if (this.data.music) play(this.music);
            if (this.postMusicSrc) play(this.postMusic);
        }
        this.flash();
        this.report();
    };

    Player.prototype.toggleMute = function () {
        this.muted = !this.muted;
        this.layers.forEach(function (layer) { layer.video.muted = false; });
        this.mix();
        this.flash();
        this.report();
    };

    Player.prototype.current = function () { return this.slides[this.index]; };

    /* Prépare la diapositive dans un calque caché ; appelle done(ok) quand l'image ou la vidéo est prête. */
    Player.prototype.prepare = function (layer, index, done) {
        if (layer.index === index) {
            if (layer.ready) done(layer.ok);
            else layer.waiters.push(done);
            return;
        }
        var slide = this.slides[index];
        layer.index = index;
        layer.ready = false;
        layer.ok = false;
        layer.waiters = [done];
        var settle = function (ok) {
            if (layer.index !== index || layer.ready) return;
            layer.ready = true;
            layer.ok = ok;
            var waiters = layer.waiters;
            layer.waiters = [];
            waiters.forEach(function (waiter) { waiter(ok); });
        };
        setTimeout(function () { settle(false); }, READY_TIMEOUT);
        layer.video.pause();
        layer.backdrop.style.backgroundImage = '';
        if (slide.type === 'video') {
            layer.image.style.display = 'none';
            layer.video.style.display = '';
            if (slide.poster) layer.backdrop.style.backgroundImage = 'url("' + slide.poster + '")';
            layer.video.oncanplay = function () { settle(true); };
            layer.video.onerror = function () { settle(false); };
            layer.video.src = slide.src;
            layer.video.load();
        } else {
            layer.video.style.display = 'none';
            layer.video.removeAttribute('src');
            layer.image.style.display = '';
            layer.backdrop.style.backgroundImage = 'url("' + slide.src + '")';
            layer.image.onload = function () { settle(true); };
            layer.image.onerror = function () { settle(false); };
            layer.image.src = slide.src;
            if (layer.image.complete && layer.image.naturalWidth > 0) settle(true);
        }
    };

    Player.prototype.show = function (index, first) {
        var self = this;
        var token = ++this.token;
        var back = this.layers[1 - this.front];
        this.index = index;
        this.renderCount();
        this.prepare(back, index, function (ok) {
            if (token !== self.token) return;
            if (!ok) {
                // Média illisible : la suivante (sans boucler à l'infini sur un diaporama illisible).
                self.failures = (self.failures || 0) + 1;
                if (self.failures >= self.slides.length) return self.finish();
                return self.advance(1);
            }
            self.failures = 0;
            self.reveal(back, first);
        });
        this.report();
    };

    Player.prototype.reveal = function (layer, first) {
        var self = this;
        var previous = this.layers[this.front];
        var slide = this.current();
        this.front = this.layers.indexOf(layer);
        layer.element.style.transitionDuration = first ? '0s' : this.crossfade + 's';
        layer.element.style.zIndex = '2';
        previous.element.style.zIndex = '1';
        layer.element.style.opacity = '1';
        if (previous !== layer) {
            previous.element.style.transitionDuration = this.crossfade + 's';
            previous.element.style.opacity = '0';
        }
        // Effet Ken Burns léger sur les photos : zoom lent pendant toute la diapositive.
        var image = layer.image;
        image.style.transition = 'none';
        image.style.transform = 'scale(1)';
        if (slide.type === 'image') {
            image.offsetWidth; // eslint-disable-line no-unused-expressions
            image.style.transition = 'transform ' + (slide.duration + this.crossfade) + 's linear';
            image.style.transform = 'scale(' + KEN_BURNS + ')';
        } else {
            try { if (layer.video.currentTime > 0.05) layer.video.currentTime = 0; } catch (e) { /* ignoré */ }
            if (!this.paused) play(layer.video);
        }
        if (first) {
            $('tv-black').style.transitionDuration = this.edgeFade + 's';
            setTimeout(function () { $('tv-black').style.opacity = '0'; }, 30);
        }
        this.elapsed = 0;
        this.last = Date.now();
        this.renderCaption(slide);
        this.mix(slide);
        // L'ancienne vidéo s'arrête après le fondu ; la diapositive suivante se prépare dans le calque libéré.
        setTimeout(function () {
            if (self.layers[self.front] !== layer) return;
            previous.video.pause();
            if (self.index + 1 < self.slides.length || self.data.loop) {
                self.prepare(previous, (self.index + 1) % self.slides.length, function () {});
            }
        }, (first ? 0 : this.crossfade * 1000) + 200);
    };

    Player.prototype.tick = function () {
        var now = Date.now();
        var dt = (now - (this.last || now)) / 1000;
        this.last = now;
        this.fadeAudio(dt);
        if (!this.playing || this.paused || this.index < 0) return;
        var layer = this.layers[this.front];
        if (layer.index !== this.index) return; // diapositive en préparation
        var slide = this.current();
        var end;
        if (slide.type === 'video') {
            var duration = isFinite(layer.video.duration) && layer.video.duration > 0 ? layer.video.duration : slide.duration;
            this.elapsed = layer.video.currentTime;
            end = Math.max(0.5, duration - (duration > this.crossfade * 2 ? this.crossfade : 0));
        } else {
            this.elapsed += dt;
            end = slide.duration;
        }
        $('tv-progress').style.width = ((this.index + Math.min(1, this.elapsed / end)) / this.slides.length * 100) + '%';
        if (this.elapsed >= end) this.advance(1);
        if (now - this.reportedAt > REPORT_EVERY) this.report();
    };

    /* Musique de fond, musique de la publication, son des vidéos : volumes visés, atteints en fondu. */
    Player.prototype.mix = function (slide) {
        slide = slide || this.current();
        if (!slide) return;
        var postSrc = slide.music ? slide.music.src : null;
        if (postSrc && postSrc !== this.postMusicSrc) {
            this.postMusicSrc = postSrc;
            this.postMusic.src = postSrc;
            this.postMusic.volume = 0;
            var start = slide.music.start || 0;
            var audio = this.postMusic;
            audio.onloadedmetadata = function () { try { audio.currentTime = start; } catch (e) { /* ignoré */ } };
            if (!this.paused) play(audio);
        }
        var own = slide.type === 'video' && slide.sound;
        this.volumes.post = this.muted || !postSrc ? 0 : 1;
        this.volumes.music = this.muted || own || postSrc ? 0 : 0.8;
        var front = this.layers[this.front].video;
        front.muted = this.muted;
        front.volume = 1;
    };

    Player.prototype.fadeAudio = function (dt) {
        var step = dt / this.crossfade;
        var pairs = [[this.music, this.volumes.music], [this.postMusic, this.volumes.post]];
        pairs.forEach(function (pairItem) {
            var element = pairItem[0];
            var target = pairItem[1];
            var volume = element.volume;
            if (volume < target) element.volume = Math.min(target, volume + step);
            else if (volume > target) element.volume = Math.max(target, volume - step);
        });
        if (this.postMusicSrc && this.volumes.post === 0 && this.postMusic.volume === 0 && !this.postMusic.paused) {
            this.postMusic.pause();
            this.postMusicSrc = null;
        }
    };

    Player.prototype.renderCaption = function (slide) {
        var parts = [];
        if (slide.date) {
            var date = new Date(slide.date);
            if (!isNaN(date.getTime())) parts.push(date.getDate() + ' ' + MONTHS[date.getMonth()] + ' ' + date.getFullYear());
        }
        if (slide.location) parts.push(slide.location);
        $('tv-text').textContent = slide.caption || '';
        $('tv-meta').textContent = parts.join(' · ');
        $('tv-caption').style.display = slide.caption || parts.length ? '' : 'none';
    };

    Player.prototype.renderCount = function () {
        $('tv-count').textContent = (this.index + 1) + ' / ' + this.slides.length;
    };

    /* Compteur et barre affichés quelques secondes après une commande. */
    Player.prototype.flash = function () {
        var hud = $('tv-hud');
        hud.style.opacity = '1';
        clearTimeout(this.hudTimer);
        this.hudTimer = setTimeout(function () { hud.style.opacity = ''; }, 3000);
    };

    /* ---------- Commandes du téléphone, état renvoyé ---------- */

    Player.prototype.poll = function () {
        var self = this;
        request('GET', this.commandsUrl + '?apres=' + this.seq, null, function (status, json) {
            if (status === 404) {
                window.location.replace(self.home);
                return;
            }
            var commands = json && json.commands ? json.commands : [];
            commands.forEach(function (command) {
                self.seq = Math.max(self.seq, command.seq);
                self.run(command.action);
            });
            if (commands.length) self.report();
            setTimeout(function () { self.poll(); }, POLL_COMMANDS);
        });
    };

    Player.prototype.run = function (action) {
        if (action === 'start' || (action === 'toggle' && !this.playing)) {
            if (!this.playing) this.start();
            else if (this.paused) this.togglePause();
        } else if (action === 'toggle') this.togglePause();
        else if (action === 'next') this.next();
        else if (action === 'prev') this.prev();
        else if (action === 'stop') this.finish();
        else if (action === 'mute') this.toggleMute();
    };

    Player.prototype.report = function () {
        var self = this;
        this.reportedAt = Date.now();
        clearTimeout(this.reportTimer);
        this.reportTimer = setTimeout(function () {
            request('POST', self.stateUrl, {
                index: self.index,
                total: self.slides.length,
                started: self.started,
                playing: self.playing,
                paused: self.paused,
                ended: self.ended,
                muted: self.muted,
                seq: self.seq,
            }, null);
        }, 200);
    };

    /* Taille de la fenêtre réelle, au cas où le navigateur se trompe sur celle de l'écran. */
    function fit(root) {
        var resize = function () {
            var width = window.innerWidth || document.documentElement.clientWidth;
            var height = window.innerHeight || document.documentElement.clientHeight;
            if (width > 0 && height > 0) {
                root.style.width = width + 'px';
                root.style.height = height + 'px';
            }
        };
        window.addEventListener('resize', resize);
        resize();
    }

    function boot() {
        var root = $('tv');
        if (!root) return;
        fit(root);
        if (root.getAttribute('data-mode') === 'pair') pair(root);
        else new Player(root); // eslint-disable-line no-new
    }

    if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', boot);
    else boot();
}());

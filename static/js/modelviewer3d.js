/*
 * WebGL viewer for the files written by `php aowow --build=modelviewer`.
 * Loaded only when the config MODELVIEWER_3D is enabled. Shows the model of the current page below Quick Facts
 * and replaces ModelViewer.show() (the "View in 3D" button) with a larger view of the same model.
 * Models are drawn in their bind pose (no animations).
 */

(function ()
{
    if (typeof ModelViewer == 'undefined' || typeof Lightbox == 'undefined')
        return;

    var BLEND_OPAQUE   = 0,
        BLEND_ALPHAKEY = 1,
        BLEND_ALPHA    = 2,
        BLEND_NOALPHA  = 3,
        BLEND_ADD      = 4,
        BLEND_MOD      = 5,
        BLEND_MOD2X    = 6,

        MAT_UNLIT      = 0x01,

        TEX_HARDCODED  = 0,

        TEX_BODY       = 1,
        TEX_CAPE       = 2,
        TEX_HAIR       = 6,
        TEX_FUR        = 8,

        KINDS          = { 1: 'npc', 2: 'object', 3: 'item' },  // ModelViewer.show() types
        STORAGE_KEY    = 'aowow_modelviewer3d_hidden',
        STORAGE_CHAR   = 'aowow_modelviewer3d_character',

        // inventory types shown on a character: shirt, chest, waist, legs, feet, wrists, hands, back, tabard, robe
        WORN_SLOTS     = [4, 5, 6, 7, 8, 9, 10, 16, 19, 20],
        RACES          = [1, 2, 3, 4, 5, 6, 7, 8, 10, 11],
        DEFAULT_CHAR   = { race: 1, sex: 0 },               // human male

        // body texture regions in a 256x256 layout, scaled to the skin size; item regions in ItemDisplayInfo order
        REGIONS        = [[0, 0, 128, 64], [0, 64, 128, 64], [0, 128, 128, 32], [128, 0, 128, 64], [128, 64, 128, 32], [128, 96, 128, 64], [128, 160, 128, 64], [128, 224, 128, 32]],
        RG_TORSO_UPPER = 3,
        RG_LEG_UPPER   = 5,
        RG_FACE_UPPER  = [0, 160, 128, 32],
        RG_FACE_LOWER  = [0, 192, 128, 64],
        FOV            = Math.PI / 4;

    var VS = [
        'attribute vec3 aPos;',
        'attribute vec3 aNrm;',
        'attribute vec2 aUv;',
        'uniform mat4 uMvp;',
        'varying vec3 vNrm;',
        'varying vec2 vUv;',
        'void main() {',
        '    vNrm = aNrm;',
        '    vUv = aUv;',
        '    gl_Position = uMvp * vec4(aPos, 1.0);',
        '}'
    ].join('\n');

    var FS = [
        'precision mediump float;',
        'uniform sampler2D uTex;',
        'uniform vec3 uLight;',
        'uniform float uAlphaRef;',
        'uniform float uUnlit;',
        'varying vec3 vNrm;',
        'varying vec2 vUv;',
        'void main() {',
        '    vec4 c = texture2D(uTex, vUv);',
        '    if (c.a < uAlphaRef) discard;',
        '    float d = max(dot(normalize(vNrm), uLight), 0.0);',
        '    float l = mix(0.45 + 0.75 * d, 1.0, uUnlit);',
        '    gl_FragColor = vec4(c.rgb * l, c.a);',
        '}'
    ].join('\n');

    function baseUrl()
    {
        return (window.g_modelViewer3d && g_modelViewer3d.url) || (g_staticUrl + '/modelviewer');
    }

    function getJSON(url)
    {
        return fetch(url).then(function (r)
        {
            if (!r.ok)
                throw new Error(url + ': ' + r.status);

            return r.json();
        });
    }

    // resolves with [display, mesh]; shared by the inline and the lightbox viewer
    var dataCache = {};
    function loadModelData(kind, displayId)
    {
        var key = kind + '/' + displayId;
        if (!dataCache[key])
        {
            dataCache[key] = getJSON(baseUrl() + '/models/' + key + '.json').then(function (disp)
            {
                return getJSON(baseUrl() + '/models/mesh/' + disp.mesh + '.json').then(function (mesh) { return [disp, mesh]; });
            });
            dataCache[key].catch(function () { delete dataCache[key]; });
        }

        return dataCache[key];
    }

    var jsonCache = {};
    function cachedJSON(url)
    {
        if (!jsonCache[url])
        {
            jsonCache[url] = getJSON(url);
            jsonCache[url].catch(function () { delete jsonCache[url]; });
        }

        return jsonCache[url];
    }

    function loadImage(url)
    {
        return new Promise(function (resolve)
        {
            var img = new Image();
            img.onload  = function () { resolve(img); };
            img.onerror = function () { resolve(null); };
            img.crossOrigin = 'anonymous';
            img.src = url;
        });
    }

    // geoset group => submesh id for the slot an item is worn in (wowdev.wiki ItemDisplayInfo geosetGroup)
    function wornGeosets(slot, g)
    {
        switch (slot)
        {
            case 10: return { 4: 401 + g[0] };                                      // gloves
            case 8:  return { 5: 501 + g[0] };                                      // boots
            case 4:
            case 5:
            case 20: return { 8: 801 + g[0], 10: 1001 + g[1], 13: 1301 + g[2] };   // sleeves, doublet, robe
            case 7:  return { 9: 901 + g[1], 13: 1301 + g[2] };                     // knee pads, trousers or robe
            case 6:  return { 18: 1801 + g[0] };                                    // belt
            case 19: return { 12: 1202 };                                           // tabard
            case 16: return { 15: g[0] ? 1501 + g[0] : 1502 };                      // cape
        }

        return {};
    }

    var curChar = null;                                     // current choice, kept in memory too as storage can refuse writes

    function charGet()
    {
        if (curChar)
            return curChar;

        try
        {
            var c = JSON.parse(localStorage.getItem(STORAGE_CHAR));
            if (c && RACES.indexOf(c.race) != -1 && (c.sex == 0 || c.sex == 1))
                return c;
        }
        catch (e) { }

        return { race: DEFAULT_CHAR.race, sex: DEFAULT_CHAR.sex };
    }

    function charSet(c)
    {
        curChar = c;
        try { localStorage.setItem(STORAGE_CHAR, JSON.stringify(c)); } catch (e) { }
    }

    function storageGet()
    {
        try { return localStorage.getItem(STORAGE_KEY) == '1'; } catch (e) { return false; }
    }

    function storageSet(hidden)
    {
        try { localStorage.setItem(STORAGE_KEY, hidden ? '1' : '0'); } catch (e) { }
    }

    /* matrices (column major) */

    function perspective(fov, aspect, near, far)
    {
        var f = 1 / Math.tan(fov / 2), nf = 1 / (near - far);
        return [f / aspect, 0, 0, 0,  0, f, 0, 0,  0, 0, (far + near) * nf, -1,  0, 0, 2 * far * near * nf, 0];
    }

    function lookAt(eye, at, up)
    {
        var z = norm(sub(eye, at)), x = norm(cross(up, z)), y = cross(z, x);
        return [x[0], y[0], z[0], 0,  x[1], y[1], z[1], 0,  x[2], y[2], z[2], 0,  -dot(x, eye), -dot(y, eye), -dot(z, eye), 1];
    }

    function mul(a, b)
    {
        var r = [];
        for (var c = 0; c < 4; c++)
            for (var rw = 0; rw < 4; rw++)
                r[c * 4 + rw] = a[rw] * b[c * 4] + a[4 + rw] * b[c * 4 + 1] + a[8 + rw] * b[c * 4 + 2] + a[12 + rw] * b[c * 4 + 3];
        return r;
    }

    function sub(a, b)   { return [a[0] - b[0], a[1] - b[1], a[2] - b[2]]; }
    function dot(a, b)   { return a[0] * b[0] + a[1] * b[1] + a[2] * b[2]; }
    function cross(a, b) { return [a[1] * b[2] - a[2] * b[1], a[2] * b[0] - a[0] * b[2], a[0] * b[1] - a[1] * b[0]]; }
    function norm(a)     { var l = Math.sqrt(dot(a, a)) || 1; return [a[0] / l, a[1] / l, a[2] / l]; }

    // character models: explicit geosets for hair/facial groups (0..3), worn items per group, else first variant of the group
    function geosetVisible(id, geosets, groups)
    {
        if (!geosets)
            return true;

        var group = Math.floor(id / 100);
        if (groups && groups[group] != null && group > 0)
            return id == groups[group];

        if (id < 400)
            return geosets.indexOf(id) != -1;

        return id % 100 == 1;
    }

    /* one WebGL context per canvas */

    function Viewer(canvas, opts)
    {
        var gl, prog, loc = {}, fallbackTex,
            model  = null,
            cam    = { yaw: 0, pitch: 0.15, dist: 10 },
            drag   = null,
            frame  = 0,
            loadId = 0;

        function initGL()
        {
            gl = canvas.getContext('webgl', { alpha: false, antialias: true }) || canvas.getContext('experimental-webgl');
            if (!gl)
                return false;

            var compile = function (type, src)
            {
                var s = gl.createShader(type);
                gl.shaderSource(s, src);
                gl.compileShader(s);
                return s;
            };

            prog = gl.createProgram();
            gl.attachShader(prog, compile(gl.VERTEX_SHADER, VS));
            gl.attachShader(prog, compile(gl.FRAGMENT_SHADER, FS));
            gl.linkProgram(prog);
            if (!gl.getProgramParameter(prog, gl.LINK_STATUS))
                return false;

            ['aPos', 'aNrm', 'aUv'].forEach(function (n) { loc[n] = gl.getAttribLocation(prog, n); });
            ['uMvp', 'uTex', 'uLight', 'uAlphaRef', 'uUnlit'].forEach(function (n) { loc[n] = gl.getUniformLocation(prog, n); });

            fallbackTex = gl.createTexture();
            gl.bindTexture(gl.TEXTURE_2D, fallbackTex);
            gl.texImage2D(gl.TEXTURE_2D, 0, gl.RGBA, 1, 1, 0, gl.RGBA, gl.UNSIGNED_BYTE, new Uint8Array([150, 150, 150, 255]));

            return true;
        }

        function loadTexture(url)
        {
            var id  = loadId,
                tex = gl.createTexture();
            gl.bindTexture(gl.TEXTURE_2D, tex);
            gl.texImage2D(gl.TEXTURE_2D, 0, gl.RGBA, 1, 1, 0, gl.RGBA, gl.UNSIGNED_BYTE, new Uint8Array([150, 150, 150, 255]));

            var img = new Image();
            img.onload = function ()
            {
                if (id != loadId)                           // tex was deleted by free(); binding it fails and the upload would hit another texture
                    return;

                var pot = !(img.width & (img.width - 1)) && !(img.height & (img.height - 1));
                gl.bindTexture(gl.TEXTURE_2D, tex);
                gl.texImage2D(gl.TEXTURE_2D, 0, gl.RGBA, gl.RGBA, gl.UNSIGNED_BYTE, img);
                gl.texParameteri(gl.TEXTURE_2D, gl.TEXTURE_WRAP_S, pot ? gl.REPEAT : gl.CLAMP_TO_EDGE);
                gl.texParameteri(gl.TEXTURE_2D, gl.TEXTURE_WRAP_T, pot ? gl.REPEAT : gl.CLAMP_TO_EDGE);
                gl.texParameteri(gl.TEXTURE_2D, gl.TEXTURE_MIN_FILTER, pot ? gl.LINEAR_MIPMAP_LINEAR : gl.LINEAR);
                gl.texParameteri(gl.TEXTURE_2D, gl.TEXTURE_MAG_FILTER, gl.LINEAR);
                if (pot)
                    gl.generateMipmap(gl.TEXTURE_2D);
                redraw();
            };
            img.crossOrigin = 'anonymous';                // WebGL rejects cross-origin images without CORS (MODELVIEWER_URL on another host)
            img.src = url;

            return tex;
        }

        function free()
        {
            ++loadId;
            if (!model)
                return;

            model.buffers.forEach(function (b) { gl.deleteBuffer(b); });
            model.textures.forEach(function (t) { gl.deleteTexture(t); });
            model = null;
        }

        function textureFromCanvas(c)
        {
            var tex = gl.createTexture();
            gl.bindTexture(gl.TEXTURE_2D, tex);
            gl.texImage2D(gl.TEXTURE_2D, 0, gl.RGBA, gl.RGBA, gl.UNSIGNED_BYTE, c);
            gl.texParameteri(gl.TEXTURE_2D, gl.TEXTURE_WRAP_S, gl.CLAMP_TO_EDGE);
            gl.texParameteri(gl.TEXTURE_2D, gl.TEXTURE_WRAP_T, gl.CLAMP_TO_EDGE);
            gl.texParameteri(gl.TEXTURE_2D, gl.TEXTURE_MIN_FILTER, gl.LINEAR);
            gl.texParameteri(gl.TEXTURE_2D, gl.TEXTURE_MAG_FILTER, gl.LINEAR);
            return tex;
        }

        // upright: item models lie along +x (blade, handle); stand them up so they fill the tall canvas
        // glTex: ready textures by M2 texture type (the composited character skin)
        function build(disp, mesh, upright, glTex)
        {
            var pos = mesh.v, nrm = mesh.n,
                bx  = sub(mesh.box[1], mesh.box[0]);

            upright = upright && bx[0] > bx[1] && bx[0] > bx[2];
            if (upright)
            {
                pos = new Float32Array(mesh.v.length);
                nrm = new Float32Array(mesh.n.length);
                for (var k = 0; k < pos.length; k += 3)     // rotate about y: x becomes up
                {
                    pos[k] = -mesh.v[k + 2]; pos[k + 1] = mesh.v[k + 1]; pos[k + 2] = mesh.v[k];
                    nrm[k] = -mesh.n[k + 2]; nrm[k + 1] = mesh.n[k + 1]; nrm[k + 2] = mesh.n[k];
                }
            }

            var mkBuf = function (target, data)
            {
                var b = gl.createBuffer();
                gl.bindBuffer(target, b);
                gl.bufferData(target, data, gl.STATIC_DRAW);
                return b;
            };

            var m = {
                buffers: [
                    mkBuf(gl.ARRAY_BUFFER, new Float32Array(pos)),
                    mkBuf(gl.ARRAY_BUFFER, new Float32Array(nrm)),
                    mkBuf(gl.ARRAY_BUFFER, new Float32Array(mesh.uv)),
                    mkBuf(gl.ELEMENT_ARRAY_BUFFER, new Uint16Array(mesh.i))
                ],
                textures: [],
                batches:  []
            };

            for (var gt in glTex || {})
                m.textures.push(glTex[gt]);

            var texByKey = {};
            var texture = function (key)
            {
                if (!key)
                    return fallbackTex;

                if (!texByKey[key])
                {
                    texByKey[key] = loadTexture(baseUrl() + '/textures2/' + key + '.png');
                    m.textures.push(texByKey[key]);
                }

                return texByKey[key];
            };

            mesh.b.forEach(function (b)
            {
                if (!geosetVisible(b.g, disp.geosets, disp.groups))
                    return;

                var t = mesh.tex[b.t], key = null;
                if (t)
                    key = t.type == TEX_HARDCODED ? t.file : (disp.tex[t.type] || null);

                var tex = t && glTex && glTex[t.type] ? glTex[t.type] : texture(key);
                m.batches.push({ start: b.s, count: b.c, blend: b.b, flags: b.f, order: (b.b > BLEND_ALPHAKEY ? 1000 : 0) + b.p * 10 + b.l, tex: tex });
            });

            m.batches.sort(function (a, b) { return a.order - b.order; });

            // frame only what is drawn; hidden geosets can stick out far
            var min = [Infinity, Infinity, Infinity], max = [-Infinity, -Infinity, -Infinity];
            m.batches.forEach(function (b)
            {
                for (var i = b.start; i < b.start + b.count; i++)
                    for (var j = 0, v = mesh.i[i] * 3; j < 3; j++)
                    {
                        min[j] = Math.min(min[j], pos[v + j]);
                        max[j] = Math.max(max[j], pos[v + j]);
                    }
            });
            if (!m.batches.length)
            {
                m.buffers.forEach(function (b) { gl.deleteBuffer(b); });
                m.textures.forEach(function (t) { gl.deleteTexture(t); });
                return;
            }

            var ext    = sub(max, min),
                halfW  = Math.max(ext[0], ext[1]) / 2,
                halfH  = ext[2] / 2,
                aspect = canvas.width / canvas.height;

            m.center = [(min[0] + max[0]) / 2, (min[1] + max[1]) / 2, (min[2] + max[2]) / 2];
            m.radius = Math.max(0.1, Math.sqrt(dot(ext, ext)) / 2);

            model     = m;
            cam.yaw   = disp.yaw || (upright ? Math.PI / 2 : 0); // blades and axe heads face the side
            cam.pitch = 0.15;
            cam.dist  = (Math.max(halfH, halfW / aspect) / Math.tan(FOV / 2) + halfW) * (opts.zoom || 1.1);

            redraw();
        }

        function setBlend(mode)
        {
            gl.depthMask(mode <= BLEND_ALPHAKEY);
            if (mode <= BLEND_ALPHAKEY)
            {
                gl.disable(gl.BLEND);
                return;
            }

            gl.enable(gl.BLEND);
            switch (mode)
            {
                case BLEND_ALPHA:   gl.blendFunc(gl.SRC_ALPHA, gl.ONE_MINUS_SRC_ALPHA); break;
                case BLEND_NOALPHA: gl.blendFunc(gl.ONE, gl.ONE);                       break;
                case BLEND_ADD:     gl.blendFunc(gl.SRC_ALPHA, gl.ONE);                 break;
                case BLEND_MOD:     gl.blendFunc(gl.DST_COLOR, gl.ZERO);                break;
                case BLEND_MOD2X:   gl.blendFunc(gl.DST_COLOR, gl.SRC_COLOR);           break;
                default:            gl.blendFunc(gl.SRC_ALPHA, gl.ONE_MINUS_SRC_ALPHA);
            }
        }

        function draw()
        {
            frame = 0;

            gl.viewport(0, 0, canvas.width, canvas.height);
            gl.clearColor(0.08, 0.08, 0.08, 1);
            gl.clear(gl.COLOR_BUFFER_BIT | gl.DEPTH_BUFFER_BIT);

            if (!model)
                return;

            var c   = model.center,
                cp  = Math.cos(cam.pitch),
                dir = [cp * Math.cos(cam.yaw), cp * Math.sin(cam.yaw), Math.sin(cam.pitch)],
                eye = [c[0] + dir[0] * cam.dist, c[1] + dir[1] * cam.dist, c[2] + dir[2] * cam.dist],
                mvp = mul(perspective(FOV, canvas.width / canvas.height, cam.dist / 100, cam.dist + model.radius * 4), lookAt(eye, c, [0, 0, 1]));

            gl.useProgram(prog);
            gl.enable(gl.DEPTH_TEST);
            gl.disable(gl.CULL_FACE);
            gl.uniformMatrix4fv(loc.uMvp, false, new Float32Array(mvp));
            gl.uniform3fv(loc.uLight, norm([dir[0] + 0.3, dir[1] - 0.5, dir[2] + 0.8]));
            gl.uniform1i(loc.uTex, 0);

            [['aPos', 3], ['aNrm', 3], ['aUv', 2]].forEach(function (a, i)
            {
                gl.bindBuffer(gl.ARRAY_BUFFER, model.buffers[i]);
                gl.enableVertexAttribArray(loc[a[0]]);
                gl.vertexAttribPointer(loc[a[0]], a[1], gl.FLOAT, false, 0, 0);
            });
            gl.bindBuffer(gl.ELEMENT_ARRAY_BUFFER, model.buffers[3]);
            gl.activeTexture(gl.TEXTURE0);

            model.batches.forEach(function (b)
            {
                setBlend(b.blend);
                gl.uniform1f(loc.uAlphaRef, b.blend == BLEND_ALPHAKEY ? 0.878 : (b.blend == BLEND_OPAQUE ? -1 : 0.004));
                gl.uniform1f(loc.uUnlit, b.flags & MAT_UNLIT ? 1 : 0);
                gl.bindTexture(gl.TEXTURE_2D, b.tex);
                gl.drawElements(gl.TRIANGLES, b.count, gl.UNSIGNED_SHORT, b.start * 2);
            });

            gl.depthMask(true);
        }

        function redraw()
        {
            if (gl && !frame)
                frame = requestAnimationFrame(draw);
        }

        /* input */

        function pointer(e)
        {
            var t = e.touches ? e.touches[0] : e;
            return [t.clientX, t.clientY];
        }

        canvas.addEventListener('mousedown', function (e)
        {
            drag = pointer(e);
            e.preventDefault();
        });

        // one finger drags the model; the page can still scroll with a vertical swipe outside the canvas
        canvas.addEventListener('touchstart', function (e)
        {
            drag = pointer(e);
        }, { passive: true });

        var onMove = function (e)
        {
            if (!drag)
                return;

            var p = pointer(e);
            cam.yaw  -= (p[0] - drag[0]) * 0.01;
            cam.pitch = Math.max(-1.5, Math.min(1.5, cam.pitch + (p[1] - drag[1]) * 0.01));
            drag = p;
            redraw();
            if (e.cancelable)
                e.preventDefault();
        };

        window.addEventListener('mousemove', onMove);
        canvas.addEventListener('touchmove', onMove, { passive: false });
        window.addEventListener('mouseup',   function () { drag = null; });
        window.addEventListener('touchend',  function () { drag = null; });

        if (opts.wheel)
        {
            canvas.addEventListener('wheel', function (e)
            {
                if (!model)
                    return;

                cam.dist = Math.max(model.radius * 0.3, Math.min(model.radius * 20, cam.dist * (e.deltaY > 0 ? 1.1 : 1 / 1.1)));
                redraw();
                e.preventDefault();
            }, { passive: false });
        }

        var ok = initGL();
        this.webgl = ok;

        // resolves true when the model is shown
        this.load = function (kind, displayId)
        {
            free();
            redraw();

            if (!ok)
            {
                opts.message(LANG.message_nowebgl);
                return Promise.resolve(false);
            }

            var id = loadId;
            opts.message(LANG.tooltip_loading);

            return loadModelData(kind, displayId).then(function (data)
            {
                if (id != loadId)
                    return false;

                opts.message();
                build(data[0], data[1], kind == 'item');
                if (!model)
                    opts.message(LANG.message_no3dmodel);

                return !!model;
            }).catch(function ()
            {
                if (id == loadId)
                    opts.message(LANG.message_no3dmodel);
                return false;
            });
        };

        // skin with face, underwear and the item's body textures painted into their regions
        function compositeSkin(chr, regions, sex)
        {
            var url  = function (k) { return k ? baseUrl() + '/textures2/' + k + '.png' : null; },
                keys = [chr.skin, chr.faceLower, chr.faceUpper, chr.pelvis, chr.torso],
                rk   = Object.keys(regions);

            rk.forEach(function (r) { keys.push(regions[r][sex] || regions[r][sex ? 0 : 1]); });

            return Promise.all(keys.map(function (k) { return k ? loadImage(url(k)) : null; })).then(function (imgs)
            {
                if (!imgs[0])
                    return null;

                var c   = document.createElement('canvas'),
                    ctx = c.getContext('2d'),
                    f   = imgs[0].width / 256,
                    put = function (img, rect)
                    {
                        if (img)
                            ctx.drawImage(img, rect[0] * f, rect[1] * f, rect[2] * f, rect[3] * f);
                    };

                c.width  = imgs[0].width;
                c.height = imgs[0].height;
                ctx.drawImage(imgs[0], 0, 0);
                put(imgs[1], RG_FACE_LOWER);
                put(imgs[2], RG_FACE_UPPER);
                put(imgs[3], REGIONS[RG_LEG_UPPER]);
                put(imgs[4], REGIONS[RG_TORSO_UPPER]);
                rk.forEach(function (r, i) { put(imgs[5 + i], REGIONS[r]); });

                return c;
            });
        }

        // item page: the item's own model, or the item worn by a character for armor slots
        this.loadItem = function (displayId, slot, race, sex)
        {
            free();
            redraw();

            if (!ok)
            {
                opts.message(LANG.message_nowebgl);
                return Promise.resolve(false);
            }

            var id = loadId;
            opts.message(LANG.tooltip_loading);

            return cachedJSON(baseUrl() + '/models/item/' + displayId + '.json').then(function (item)
            {
                if (item.wear && WORN_SLOTS.indexOf(slot) != -1)
                {
                    return cachedJSON(baseUrl() + '/models/character/' + race + '-' + sex + '.json').then(function (chr)
                    {
                        return Promise.all([cachedJSON(baseUrl() + '/models/mesh/' + chr.mesh + '.json'), compositeSkin(chr, item.wear.regions, sex)]).then(function (res)
                        {
                            if (id != loadId)
                                return false;

                            var tex = {};
                            tex[TEX_HAIR] = chr.hair;
                            tex[TEX_FUR]  = chr.fur;
                            tex[TEX_CAPE] = item.wear.cape;

                            var glTex = {};
                            if (res[1])
                                glTex[TEX_BODY] = textureFromCanvas(res[1]);

                            // capes hang on the back
                            build({ tex: tex, geosets: chr.geosets, groups: wornGeosets(slot, item.wear.geosets), yaw: slot == 16 ? Math.PI : 0 }, res[0], false, glTex);
                            return true;
                        });
                    });
                }

                if (!item.mesh)
                    throw new Error('no model');

                return cachedJSON(baseUrl() + '/models/mesh/' + item.mesh + '.json').then(function (mesh)
                {
                    if (id != loadId)
                        return false;

                    build(item, mesh, true);
                    return true;
                });
            }).then(function (shown)
            {
                if (id != loadId)
                    return false;

                opts.message(model ? null : LANG.message_no3dmodel);
                return !!model;
            }).catch(function ()
            {
                if (id == loadId)
                    opts.message(LANG.message_no3dmodel);
                return false;
            });
        };

        this.free = free;
    }

    // race and gender dropdowns for items worn by a character
    function charSelects(onChange)
    {
        var cur  = charGet(),
            race = $('<select/>', { 'aria-label': LANG.race }),
            sex  = $('<select/>', { 'aria-label': LANG.gender });

        RACES.map(function (r) { return [r, g_chr_races[r] || r]; })
             .sort(function (a, b) { return $WH.strcmp(a[1], b[1]); })
             .forEach(function (r) { race.append($('<option/>', { val: r[0], text: r[1] })); });

        sex.append($('<option/>', { val: 0, text: LANG.male }), $('<option/>', { val: 1, text: LANG.female }));
        race.val(cur.race);
        sex.val(cur.sex);

        var change = function ()
        {
            cur = { race: parseInt(race.val()), sex: parseInt(sex.val()) };
            charSet(cur);
            onChange(cur);
        };

        race.on('change', change);
        sex.on('change', change);

        return $('<div/>', { 'class': 'modelviewer3d-character', css: { 'text-align': 'center', margin: '6px 0 0' } }).append(race, ' ', sex);
    }

    /* inline viewer below Quick Facts */

    function initInline()
    {
        var cfg = window.g_modelViewer3d;
        if (!cfg || !cfg.displayId || !KINDS[cfg.type])
            return;

        var qf = $('#infobox-quick-facts');
        if (!qf.length)
            return;

        var hidden  = storageGet(),
            started = false,
            viewer  = null,
            toggle  = RedButton.create(hidden ? LANG.button_show3d : LANG.button_hide3d, true, function ()
            {
                hidden = !hidden;
                storageSet(hidden);
                apply();
            }),
            // button-red floats; the inline-block wrapper lets the row center it
            btnRow  = $('<div/>', { css: { 'text-align': 'center' } }).append($('<span/>', { css: { display: 'inline-block' } }).append(toggle)),
            box     = $('<div/>', { css: { position: 'relative', margin: '0 auto' } }),
            canvas  = $('<canvas/>', { attr: { width: 1, height: 1 }, css: { display: 'block', cursor: 'move', 'touch-action': 'pan-y' } })[0],
            msg     = $('<div/>', { css: { position: 'absolute', left: 0, right: 0, top: '45%', 'text-align': 'center', color: '#ccc', 'font-size': '11px' } }),
            screen  = $('<div/>', { css: { position: 'relative' } }),
            td      = $('<td/>').append($('<div/>', { 'class': 'infobox-spacer' }), btnRow, box.css('margin-top', '6px').append(screen.append(canvas, msg))),
            rows    = $('<tr/>', { id: 'infobox-model3d' }).append(td);

        toggle.id = 'infobox-model3d-toggle';
        rows.insertAfter(qf.closest('tr').next('tr'));

        function start()
        {
            if (started || hidden)
                return;

            started = true;

            // fixed pixel size: a percentage width would let the canvas widen the infobox table
            var w = Math.min(td.width() || 200, 300), h = Math.round(w * 1.2), dpr = window.devicePixelRatio || 1;
            canvas.width        = Math.round(w * dpr);
            canvas.height       = Math.round(h * dpr);
            canvas.style.width  = w + 'px';
            canvas.style.height = h + 'px';

            viewer = new Viewer(canvas, { message: function (t) { msg.text(t || '').toggle(!!t); } });

            var onDone = function (shown)
            {
                if (!shown && viewer.webgl)                 // nothing to show: drop the whole section; without WebGL keep its message
                    rows.remove();
            };

            if (KINDS[cfg.type] != 'item')
                viewer.load(KINDS[cfg.type], cfg.displayId).then(onDone);
            else
            {
                var nLoads = 0,
                    reload = function (c) { nLoads++; return viewer.loadItem(cfg.displayId, cfg.slot, c.race, c.sex); };

                // a race or gender change supersedes the first load, which then resolves false too
                reload(charGet()).then(function (shown) { if (nLoads == 1) onDone(shown); });
                if (WORN_SLOTS.indexOf(cfg.slot) != -1)
                    box.append(charSelects(reload));
            }
        }

        function apply()
        {
            RedButton.setText(toggle, hidden ? LANG.button_show3d : LANG.button_hide3d);
            box.toggle(!hidden);
            if (!hidden)
                start();
        }

        // fetch the model files once the section is close to the viewport
        if (hidden || !('IntersectionObserver' in window))
            apply();
        else
        {
            var io = new IntersectionObserver(function (entries)
            {
                if (entries.some(function (e) { return e.isIntersecting; }))
                {
                    io.disconnect();
                    apply();
                }
            }, { rootMargin: '200px' });
            io.observe(box[0]);
        }
    }

    $(document).ready(initInline);

    /* "View in 3D" lightbox */

    var lbViewer = null, lbMsg;

    function onShow(dest, first, opt)
    {
        Lightbox.setSize(620, 452);

        if (first)
        {
            dest = $(dest);
            dest.addClass('modelviewer');

            var screen = $('<div/>', { 'class': 'modelviewer-screen', css: { position: 'relative' } }),
                canvas = $('<canvas/>', { attr: { width: 600, height: 400 }, css: { display: 'block', cursor: 'move', 'touch-action': 'none' } })[0];

            lbMsg = $('<div/>', { css: { position: 'absolute', left: 0, right: 0, top: '45%', color: '#ccc', 'font-size': '13px' } });
            screen.append(canvas, lbMsg);
            dest.append($('<div/>', { css: { 'background-color': '#181818' } }).append(screen));

            var close = $('<a/>', { 'class': 'modelviewer-close', href: 'javascript:;', click: Lightbox.hide }).append($('<span/>'));
            dest.append($('<div/>', { css: { 'float': 'right' } }).append(close));
            dest.append($('<div/>', { css: { 'float': 'left', padding: '8px 0' } }).append($('<small/>', { text: LANG.message_rotatezoom3d })));
            dest.append($('<div/>', { 'class': 'clear' }));

            lbViewer = new Viewer(canvas, { wheel: true, message: function (t) { lbMsg.text(t || '').toggle(!!t); } });
        }

        if (KINDS[opt.type] == 'item')
        {
            var c = charGet();
            lbViewer.loadItem(opt.displayId, opt.slot | 0, c.race, c.sex);
        }
        else
            lbViewer.load(KINDS[opt.type], opt.displayId);
    }

    ModelViewer.show = function (opt)
    {
        // item sets need several items on a character model, which the converter does not produce
        if (!opt || !opt.displayId || !KINDS[opt.type])
            return;

        Lightbox.show('modelviewer3d', { onShow: onShow, onHide: function () { if (lbViewer) lbViewer.free(); } }, opt);
    };
})();

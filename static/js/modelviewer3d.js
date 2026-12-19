/*
 * WebGL viewer for the files written by `php aowow --build=modelviewer`.
 * Loaded only when the config MODELVIEWER_3D is enabled. Shows the model of the current page below Quick Facts
 * and replaces ModelViewer.show() (the "View in 3D" button) with a larger view of the same model.
 * Models play one idle animation in a loop, with their particles and ribbons. Characters and humanoid NPCs wear their equipment.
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
        MAT_TWO_SIDED  = 0x04,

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
        FOV            = Math.PI / 4,
        YAW_CHARACTER  = 0.45,                              // slightly from the side, else a weapon in the hand is only seen from its tip

        // inventory type => attachment point of the item in use: shield arm, right hand, left hand
        HELD_AT        = { 13: 1, 14: 0, 15: 2, 17: 1, 21: 1, 22: 2, 23: 2, 25: 1, 26: 1 },
        // sheathe type => [main hand, off hand] attachment points; other types are not visible when put away
        SHEATHED_AT    = { 1: [26, 27], 2: [30, 31], 3: [32, 33], 4: [28, 28] },
        ATT_SHOULDER_R = 5,
        ATT_SHOULDER_L = 6,
        ATT_HEAD       = 11,

        // particle emitters (wowdev.wiki M2 particle flags)
        EMIT_SPHERE       = 2,                              // type; else a rectangle
        PART_VELOCITY     = 0x00004,                        // turned into the flight direction
        PART_WORLD        = 0x00010,                        // does not move with the emitter once it is out
        PART_BONE_SCALE   = 0x00020,
        PART_UP           = 0x00100,                        // sphere emitters: flies up instead of outwards
        PART_SPIN_BOTH    = 0x00200,
        PART_TAIL_AGE     = 0x00400,                        // tail grows from the point of emission
        PART_FLAT         = 0x01000,                        // lies in the xy plane instead of facing the camera
        PART_RANDOM_CELL  = 0x10000,
        PART_HEAD         = 0x20000,
        PART_TAIL         = 0x40000,

        MAX_PARTICLES     = 1500,                           // per viewer; above it all emitters emit less
        MAX_STEP          = 0.1,                            // seconds; after a pause the particles do not catch up
        MAX_WARMUP        = 4,
        PART_VERTEX       = 9,                              // floats: position, texture coordinates, color

        MAX_IMAGES        = 300,                            // kept in memory for the next change of equipment

        // body textures, bottom to top
        LAYERS         = [4, 7, 8, 5, 20, 19, 6, 9, 10],
        LAYERS_SKIRT   = [4, 8, 7, 5, 20, 19, 6, 9, 10],    // leg armor with a skirt covers the boots

        CLASS_DK       = 6,

        BONE_NO_PARENT_POS   = 0x01,
        BONE_NO_PARENT_SCALE = 0x02,
        BONE_NO_PARENT_ROT   = 0x04,
        BONE_BILLBOARD       = 0x08,
        BONE_BILLBOARD_Z     = 0x40;

    var VS = [
        'attribute vec3 aPos;',
        'attribute vec3 aNrm;',
        'attribute vec2 aUv;',
        'uniform mat4 uMvp;',
        'uniform mat4 uModel;',
        'uniform vec2 uUvShift;',
        'varying vec3 vNrm;',
        'varying vec2 vUv;',
        'void main() {',
        '    vNrm = mat3(uModel) * aNrm;',
        '    vUv = aUv + uUvShift;',
        '    gl_Position = uMvp * vec4(aPos, 1.0);',
        '}'
    ].join('\n');

    var FS = [
        'precision mediump float;',
        'uniform sampler2D uTex;',
        'uniform vec3 uLight;',
        'uniform float uAlphaRef;',
        'uniform float uUnlit;',
        'uniform vec4 uColor;',
        'varying vec3 vNrm;',
        'varying vec2 vUv;',
        'void main() {',
        '    vec4 c = texture2D(uTex, vUv);',
        '    if (c.a < uAlphaRef) discard;',
        '    float d = max(dot(normalize(vNrm), uLight), 0.0);',
        '    float l = mix(0.45 + 0.75 * d, 1.0, uUnlit);',
        '    gl_FragColor = vec4(c.rgb * l, c.a) * uColor;',
        '}'
    ].join('\n');

    // particles and ribbons
    var VS_FX = [
        'attribute vec3 aPos;',
        'attribute vec2 aUv;',
        'attribute vec4 aColor;',
        'uniform mat4 uMvp;',
        'varying vec2 vUv;',
        'varying vec4 vColor;',
        'void main() {',
        '    vUv = aUv;',
        '    vColor = aColor;',
        '    gl_Position = uMvp * vec4(aPos, 1.0);',
        '}'
    ].join('\n');

    var FS_FX = [
        'precision mediump float;',
        'uniform sampler2D uTex;',
        'uniform float uAlphaRef;',
        'varying vec2 vUv;',
        'varying vec4 vColor;',
        'void main() {',
        '    vec4 c = texture2D(uTex, vUv);',
        '    if (c.a < uAlphaRef) discard;',
        '    gl_FragColor = c * vColor;',
        '}'
    ].join('\n');

    function baseUrl()
    {
        return (window.g_modelViewer3d && g_modelViewer3d.url) || (g_staticUrl + '/modelviewer');
    }

    // highest version of the model files this script reads, see setup/tools/filegen/modelviewer.ss.php
    var MVZ_FORMAT = 3;

    // .mvz: magic "AOMV", uint32 format version, uint32 offset of the data, then the JSON as a zlib stream
    function getJSON(url)
    {
        return fetch(url).then(function (r)
        {
            if (!r.ok)
                throw new Error(url + ': ' + r.status);

            return r.arrayBuffer();
        }).then(function (buf)
        {
            var view = new DataView(buf);
            if (buf.byteLength < 12 || String.fromCharCode(view.getUint8(0), view.getUint8(1), view.getUint8(2), view.getUint8(3)) != 'AOMV')
                throw new Error(url + ': not a model file');

            var version = view.getUint32(4, true),
                offset  = view.getUint32(8, true);
            if (version > MVZ_FORMAT)
                throw new Error(url + ': format ' + version + ' is newer than this viewer');

            var data;
            try
            {
                data = pako.inflate(new Uint8Array(buf, offset), { toText: true });
            }
            catch (err)
            {
                console.log('Decompression error: ' + err);
                throw err;
            }

            return JSON.parse(data);
        });
    }

    var jsonCache = {};
    function cachedJSON(path)
    {
        var url = baseUrl() + '/models/' + path + '.mvz';
        if (!jsonCache[url])
        {
            jsonCache[url] = getJSON(url);
            jsonCache[url].catch(function () { delete jsonCache[url]; });
        }

        return jsonCache[url];
    }

    function getMesh(key)       { return cachedJSON('mesh/' + key).then(function (mesh) { mesh.key = key; return mesh; }); }
    function getChar(race, sex) { return cachedJSON('character/' + race + '-' + sex); }

    // resolves with null when the image is missing
    var imgCache = new Map();
    function loadImage(key)
    {
        if (imgCache.has(key))
            return imgCache.get(key);

        var p = new Promise(function (resolve)
        {
            var img = new Image();
            img.onload  = function () { resolve(img); };
            img.onerror = function () { imgCache.delete(key); resolve(null); };
            img.crossOrigin = 'anonymous';                  // WebGL rejects cross-origin images without CORS (MODELVIEWER_URL on another host)
            img.src = baseUrl() + '/textures2/' + key + '.png';
        });

        imgCache.set(key, p);
        if (imgCache.size > MAX_IMAGES)
            imgCache.delete(imgCache.keys().next().value);

        return p;
    }

    // Geoset group => submesh id of everything worn together (wowdev.wiki ItemDisplayInfo geosetGroup).
    // items: inventory type => item file
    function wornGeosets(items)
    {
        var geo = function (slot) { return items[slot] && items[slot].wear ? items[slot].wear.geosets : null; },
            r   = {},
            g, skirt = 0;

        if (g = geo(4))                                     // shirt
        {
            r[8]  = 801  + g[0];
            r[10] = 1001 + g[1];
        }

        if (g = geo(5) || geo(20))                          // chest, robe
        {
            r[8]  = 801  + g[0];
            r[10] = 1001 + g[1];
            skirt = g[2];
        }

        if (g = geo(7))                                     // legs: trousers, knee pads
        {
            r[11] = 1101 + g[0];
            r[9]  = 901  + g[1];
            skirt = skirt || g[2];
        }

        if (g = geo(8))                                     // boots
            r[5] = 501 + g[0];

        if (g = geo(10))                                    // gloves; long ones go over the sleeves
        {
            r[4] = 401 + g[0];
            if (g[0])
                r[8] = 801;
        }

        if (g = geo(6))                                     // belt
            r[18] = 1801 + g[0];

        if (items[19])                                      // tabard
            r[12] = 1202;

        if (items[16])                                      // cape
            r[15] = (g = geo(16)) && g[0] ? 1501 + g[0] : 1502;

        if (skirt)                                          // replaces the legs and what is worn on them
        {
            r[13] = 1301 + skirt;
            r[5]  = r[9] = r[11] = r[12] = 0;
        }

        return r;
    }

    // Submesh ids to draw for a character model, one per geoset group.
    // look: submesh ids of hair and facial features; worn: result of wornGeosets(); hide: helmet race masks by [hair, 1xx, 2xx, 3xx, ears]
    function visibleGeosets(mesh, look, worn, hide, race)
    {
        var has    = {},
            want   = { 7: 702 },
            r      = { 0: 1 },
            hidden = function (i) { return hide && (hide[i] >> race) & 1; };

        mesh.b.forEach(function (b) { has[b.g] = 1; });
        look.forEach(function (id) { if (id) want[Math.floor(id / 100)] = id; });

        if (hidden(0)) want[0] = 1;                         // scalp without hair
        if (hidden(1)) want[1] = 101;
        if (hidden(2)) want[2] = 201;
        if (hidden(3)) want[3] = 301;
        if (hidden(4)) want[7] = 701;

        for (var g in worn)
            want[g] = worn[g];

        for (var id in has)
        {
            g = Math.floor(id / 100);
            if (want[g] === undefined)
                want[g] = g * 100 + 1;
        }

        for (g in want)
            if (want[g])
                r[has[want[g]] ? want[g] : g * 100 + 1] = 1;

        return r;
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

    /* skeletons; transforms are 3 axes and a position: [x0 x1 x2  y0 y1 y2  z0 z1 z2  p0 p1 p2] */

    var IDENTITY = [1, 0, 0,  0, 1, 0,  0, 0, 1,  0, 0, 0];

    function transform(m, x, y, z)
    {
        return [m[0] * x + m[3] * y + m[6] * z + m[9], m[1] * x + m[4] * y + m[7] * z + m[10], m[2] * x + m[5] * y + m[8] * z + m[11]];
    }

    function combine(a, b)
    {
        var r = [], p = transform(a, b[9], b[10], b[11]);
        for (var c = 0; c < 9; c += 3)
            for (var i = 0; i < 3; i++)
                r[c + i] = a[i] * b[c] + a[3 + i] * b[c + 1] + a[6 + i] * b[c + 2];
        r[9] = p[0]; r[10] = p[1]; r[11] = p[2];
        return r;
    }

    function axis(m, c)  { return [m[c * 3], m[c * 3 + 1], m[c * 3 + 2]]; }
    function toMat4(m)   { return [m[0], m[1], m[2], 0,  m[3], m[4], m[5], 0,  m[6], m[7], m[8], 0,  m[9], m[10], m[11], 1]; }

    // list of quaternions, packed as uint16 like in the M2
    function unpackQuats(v)
    {
        var r = v.map(function (x) { return (x > 0x7FFF ? x - 0x8000 : x - 0x7FFF) / 0x7FFF; });
        for (var i = 0; i < r.length; i += 4)
        {
            var l = Math.sqrt(r[i] * r[i] + r[i + 1] * r[i + 1] + r[i + 2] * r[i + 2] + r[i + 3] * r[i + 3]) || 1;
            for (var k = i; k < i + 4; k++)
                r[k] /= l;
        }

        return r;
    }

    // first value of a track of a mesh that does not belong to a bone, [global sequence, times, values, no interpolation]
    function trackValue(mesh, tr, time, none)
    {
        if (!tr)
            return none;

        if (tr[1].length == 1)
            return tr[2][0];

        return trackValues(mesh, tr, time)[0];
    }

    function trackValues(mesh, tr, time)
    {
        var len = tr[0] < 0 ? mesh.len : mesh.gs[tr[0]];
        return sample({ t: tr[1], v: tr[2], n: tr[2].length / tr[1].length, step: !!tr[3] }, len ? time % len : 0, []);
    }

    // value of a track at a time; before the first and after the last key the value stays
    function sample(track, time, out)
    {
        var t = track.t, v = track.v, n = track.n, last = t.length - 1, i = 0, f = 0, j, k;

        if (time >= t[last])
            i = last;
        else if (time > t[0])
        {
            var hi = last;
            while (hi - i > 1)
            {
                j = (i + hi) >> 1;
                if (t[j] <= time) i = j; else hi = j;
            }

            if (!track.step)
                f = (time - t[i]) / (t[i + 1] - t[i]);
        }

        i *= n;
        if (!f)
        {
            for (k = 0; k < n; k++)
                out[k] = v[i + k];
            return out;
        }

        for (k = 0; k < n; k++)
            out[k] = v[i + n + k];

        return blend(v, i, out, f, n);
    }

    // out = a..out at f; 4 components are a rotation
    function blend(a, o, out, f, n)
    {
        var k, l = 0, sign = 1;
        if (n == 4 && a[o] * out[0] + a[o + 1] * out[1] + a[o + 2] * out[2] + a[o + 3] * out[3] < 0)
            sign = -1;

        for (k = 0; k < n; k++)
            out[k] = a[o + k] * (1 - f) + out[k] * f * sign;

        if (n == 4)
        {
            for (k = 0; k < 4; k++)
                l += out[k] * out[k];
            l = Math.sqrt(l) || 1;
            for (k = 0; k < 4; k++)
                out[k] /= l;
        }

        return out;
    }

    function getRig(mesh)
    {
        if (mesh.rig || !mesh.bones)
            return mesh.rig;

        var rig  = { bones: [], len: mesh.len, fade: 0, gs: mesh.gs, moves: false, faces: false, grip: mesh.grip || [] },
            size = Math.sqrt(dot(sub(mesh.box[1], mesh.box[0]), sub(mesh.box[1], mesh.box[0]))),
            gap  = false;

        var track = function (tr, n)
        {
            if (!tr)
                return null;

            var r = { n: n, gs: tr[0], t: tr[1], v: n == 4 ? unpackQuats(tr[2]) : tr[2], step: !!tr[3] };
            if (r.t.length > 1)
            {
                rig.moves = true;

                if (r.gs < 0)
                {
                    var a = sample(r, 0, []), b = sample(r, rig.len, []);
                    if (n == 4)
                        gap = gap || Math.abs(a[0] * b[0] + a[1] * b[1] + a[2] * b[2] + a[3] * b[3]) < 1 - 1e-6;    // 0.16 degrees
                    else
                        for (var k = 0; k < 3; k++)
                            gap = gap || Math.abs(a[k] - b[k]) > 0.0005 * size;
                }
            }

            return r;
        };

        mesh.bones.forEach(function (b)
        {
            rig.bones.push({ parent: b[0], flags: b[1], pivot: b[2], pos: track(b[3], 3), rot: track(b[4], 4), scale: track(b[5], 3) });
            rig.faces = rig.faces || !!(b[1] & (BONE_BILLBOARD | BONE_BILLBOARD_Z));
        });

        rig.grip = rig.grip.map(function (hand)
        {
            var r = {};
            for (var i in hand)
                r[i] = unpackQuats(hand[i]);
            return r;
        });

        // Some animations do not end in the pose they start with. The end of a pass is blended over the start of the next one then.
        if (gap)
            rig.fade = Math.min(mesh.blend || 150, rig.len / 2);

        return mesh.rig = rig;
    }

    // Transforms of all bones at a time in ms. view: direction to the camera; hold: [right hand, left hand] holds something
    function pose(rig, time, view, hold)
    {
        var period = rig.len - rig.fade,
            t      = period > 0 ? time % period : 0,
            w      = t < rig.fade ? t / rig.fade : 1,
            res    = [], tmp = [];

        w = w * w * (3 - 2 * w);

        var value = function (track, out)
        {
            if (track.gs >= 0)                              // runs on its own clock, not with the animation
                return sample(track, rig.gs[track.gs] ? time % rig.gs[track.gs] : 0, out);

            sample(track, t, out);
            return w < 1 && track.t.length > 1 ? blend(sample(track, t + period, tmp), 0, out, w, track.n) : out;
        };

        for (var i = 0; i < rig.bones.length; i++)
        {
            var b = rig.bones[i],
                c = b.pivot,
                p = b.parent >= 0 ? res[b.parent] : IDENTITY,
                d = b.pos ? value(b.pos, []) : [0, 0, 0],
                s = b.scale ? value(b.scale, []) : [1, 1, 1],
                q = hold && hold[0] && rig.grip[0] && rig.grip[0][i] || hold && hold[1] && rig.grip[1] && rig.grip[1][i] || (b.rot ? value(b.rot, []) : null),
                m = [s[0], 0, 0,  0, s[1], 0,  0, 0, s[2]];

            if (q)
            {
                var x = q[0], y = q[1], z = q[2], u = q[3];
                m = [(1 - 2 * (y * y + z * z)) * s[0], 2 * (x * y + z * u) * s[0], 2 * (x * z - y * u) * s[0],
                     2 * (x * y - z * u) * s[1], (1 - 2 * (x * x + z * z)) * s[1], 2 * (y * z + x * u) * s[1],
                     2 * (x * z + y * u) * s[2], 2 * (y * z - x * u) * s[2], (1 - 2 * (x * x + y * y)) * s[2]];
            }

            if (b.parent >= 0 && b.flags & (BONE_NO_PARENT_POS | BONE_NO_PARENT_SCALE | BONE_NO_PARENT_ROT))
                p = detach(p, b.flags, c);

            var rot = [m[0], m[1], m[2], m[3], m[4], m[5], m[6], m[7], m[8], 0, 0, 0],
                o   = transform(rot, c[0], c[1], c[2]);
            rot[9]  = c[0] + d[0] - o[0];
            rot[10] = c[1] + d[1] - o[1];
            rot[11] = c[2] + d[2] - o[2];

            res[i] = combine(p, rot);
            if (b.flags & (BONE_BILLBOARD | BONE_BILLBOARD_Z))
                res[i] = faceView(res[i], c, view, b.flags);
        }

        return res;
    }

    // parent transform without the parts the bone does not inherit
    function detach(p, flags, pivot)
    {
        var r = [];
        for (var c = 0; c < 3; c++)
        {
            var a = axis(p, c), l = Math.sqrt(dot(a, a)) || 1;
            for (var i = 0; i < 3; i++)
            {
                if (flags & BONE_NO_PARENT_ROT)
                    r[c * 3 + i] = i == c ? (flags & BONE_NO_PARENT_SCALE ? 1 : l) : 0;
                else
                    r[c * 3 + i] = flags & BONE_NO_PARENT_SCALE ? a[i] / l : a[i];
            }
        }

        r.push(0, 0, 0);
        if (!(flags & BONE_NO_PARENT_POS))
        {
            var to = transform(p, pivot[0], pivot[1], pivot[2]), from = transform(r, pivot[0], pivot[1], pivot[2]);
            for (i = 0; i < 3; i++)
                r[9 + i] = to[i] - from[i];
        }

        return r;
    }

    // turns the x axis of a bone towards the camera
    function faceView(m, pivot, view, flags)
    {
        var at = transform(m, pivot[0], pivot[1], pivot[2]),
            x, y, z;

        if (flags & BONE_BILLBOARD_Z)
        {
            z = norm(axis(m, 2));
            y = norm(cross(z, view));
            x = cross(y, z);
        }
        else
        {
            x = view;
            y = norm(cross([0, 0, 1], x));
            z = cross(x, y);
        }

        var r = [];
        [x, y, z].forEach(function (a, c)
        {
            var o = axis(m, c), l = Math.sqrt(dot(o, o));
            r.push(a[0] * l, a[1] * l, a[2] * l);
        });
        r.push(0, 0, 0);

        var o = transform(r, pivot[0], pivot[1], pivot[2]);
        r[9] = at[0] - o[0]; r[10] = at[1] - o[1]; r[11] = at[2] - o[2];
        return r;
    }

    // moves the vertices and normals of a mesh with its bones
    function skin(mesh, bones, verts, pos, nrm)
    {
        for (var n = 0; n < verts.length; n++)
        {
            var v = verts[n], i = v * 3, o = v * 4,
                x = mesh.v[i], y = mesh.v[i + 1], z = mesh.v[i + 2],
                a = mesh.n[i], b = mesh.n[i + 1], c = mesh.n[i + 2],
                px = 0, py = 0, pz = 0, nx = 0, ny = 0, nz = 0;

            for (var k = o; k < o + 4; k++)
            {
                var w = mesh.w[k] / 255;
                if (!w)
                    continue;

                var m = bones[mesh.wb[k]];
                px += w * (m[0] * x + m[3] * y + m[6] * z + m[9]);
                py += w * (m[1] * x + m[4] * y + m[7] * z + m[10]);
                pz += w * (m[2] * x + m[5] * y + m[8] * z + m[11]);
                nx += w * (m[0] * a + m[3] * b + m[6] * c);
                ny += w * (m[1] * a + m[4] * b + m[7] * c);
                nz += w * (m[2] * a + m[5] * b + m[8] * c);
            }

            pos[i] = px; pos[i + 1] = py; pos[i + 2] = pz;
            nrm[i] = nx; nrm[i + 1] = ny; nrm[i + 2] = nz;
        }
    }

    /* particles and ribbons: simulated here and written as triangles into one buffer per frame */

    function rnd()          { return Math.random() * 2 - 1; }
    function rotate(m, v)   { return [m[0] * v[0] + m[3] * v[1] + m[6] * v[2], m[1] * v[0] + m[4] * v[1] + m[7] * v[2], m[2] * v[0] + m[5] * v[1] + m[8] * v[2]]; }
    function along(p, d, l) { return [p[0] + d[0] * l, p[1] + d[1] * l, p[2] + d[2] * l]; }

    // value at f (0 to 1) of what changes over the life of a particle: [times, values]
    function overLife(track, f, n, none)
    {
        if (!track)
            return none;

        var t = track[0], v = track[1], r = [], i = 0;
        while (i < t.length - 1 && t[i + 1] <= f)
            i++;

        var g = i < t.length - 1 && f > t[i] ? (f - t[i]) / (t[i + 1] - t[i]) : 0;
        for (var k = 0; k < n; k++)
            r.push(g ? v[i * n + k] * (1 - g) + v[(i + 1) * n + k] * g : v[i * n + k]);

        return r;
    }

    // most particles an emitter can have at the same time, a negative rate means off
    function emitterLoad(def)
    {
        return Math.max(0, Math.max.apply(null, def.rate[2]) + (def.rateVar || 0)) * Math.max(0, Math.max.apply(null, def.life[2]) + (def.lifeVar || 0));
    }

    function emit(e, time, bone)
    {
        var d     = e.def,
            v     = function (k) { return trackValue(e.mesh, d[k], time, 0); },
            polar = v('vRange') * rnd(),
            turn  = v('hRange') * rnd(),
            speed = v('speed') * (1 + v('speedVar') * rnd()),
            z     = v('zSource'),
            world = d.flags & PART_WORLD,
            sign  = d.flags & PART_SPIN_BOTH && Math.random() < 0.5 ? -1 : 1,
            pos, dir;

        if (d.type == EMIT_SPHERE)
        {
            dir = [Math.cos(polar) * Math.cos(turn), Math.cos(polar) * Math.sin(turn), Math.sin(polar)];
            pos = along([0, 0, 0], dir, v('length') + (v('width') - v('length')) * Math.random());
            if (d.flags & PART_UP)
                dir = [0, 0, 1];
        }
        else
        {
            dir = [Math.sin(polar) * Math.cos(turn), Math.sin(polar) * Math.sin(turn), Math.cos(polar)];
            pos = [v('width') / 2 * rnd(), v('length') / 2 * rnd(), 0];  // the width runs along the x axis, as on blades
        }

        if (z)
            dir = norm(sub(pos, [0, 0, z]));

        pos = along(pos, d.pos, 1);
        dir = [dir[0] * speed, dir[1] * speed, dir[2] * speed];

        e.list.push({
            pos:   world ? transform(bone, pos[0], pos[1], pos[2]) : pos,
            vel:   world ? rotate(bone, dir) : dir,
            age:   0,
            life:  v('life') + (d.lifeVar || 0) * rnd(),
            scale: 1 + (d.scaleVar || 0) * rnd(),
            angle: sign * ((d.angle || 0) + (d.angleVar || 0) * rnd()),
            spin:  sign * ((d.spin || 0) + (d.spinVar || 0) * rnd()),
            seed:  Math.random()
        });
    }

    // time in ms, dt in seconds; share: part of the normal rate to emit
    function stepEmitter(e, time, dt, bone, share)
    {
        var d    = e.def,
            g    = trackValue(e.mesh, d.gravity, time, 0) * dt,
            slow = Math.exp(-(d.drag || 0) * dt);

        e.bone = bone;
        e.list = e.list.filter(function (p)
        {
            p.age += dt;
            if (p.age >= p.life)
                return false;

            p.vel = [p.vel[0] * slow, p.vel[1] * slow, (p.vel[2] - g) * slow];
            p.pos = along(p.pos, p.vel, dt);
            if (d.wind && p.age < d.wind[3])
                p.pos = along(p.pos, d.wind, dt);

            return true;
        });

        if (!trackValue(e.mesh, d.on, time, 1))
            return;

        e.due += Math.max(0, trackValue(e.mesh, d.rate, time, 0) + (d.rateVar || 0) * rnd()) * share * dt;
        for (; e.due >= 1; e.due--)
            emit(e, time, bone);
    }

    // a, b, c, d: corners; uv: left, top, right, bottom
    function pushQuad(out, a, b, c, d, uv, color)
    {
        [[a, uv[0], uv[1]], [b, uv[2], uv[1]], [c, uv[2], uv[3]], [a, uv[0], uv[1]], [c, uv[2], uv[3]], [d, uv[0], uv[3]]].forEach(function (v)
        {
            out.push(v[0][0], v[0][1], v[0][2], v[1], v[2], color[0], color[1], color[2], color[3]);
        });
    }

    // dir: to the camera; right, up: axes of the screen
    function drawEmitter(e, out, dir, right, up)
    {
        var d     = e.def,
            bone  = e.bone,
            world = d.flags & PART_WORLD,
            size  = d.flags & PART_BONE_SCALE ? Math.sqrt(dot(axis(bone, 0), axis(bone, 0))) : 1,
            rows  = d.grid[0],
            cols  = d.grid[1];

        e.list.forEach(function (p)
        {
            var f     = p.age / p.life,
                color = overLife(d.color, f, 3, [1, 1, 1]).concat(overLife(d.alpha, f, 1, [1])),
                scale = overLife(d.scale, f, 2, [1, 1]),
                s     = p.scale * size,
                cell  = d.flags & PART_RANDOM_CELL ? Math.floor(p.seed * rows * cols) : Math.floor(overLife(d.cell, f, 1, [0])[0]) % (rows * cols),
                uv    = [cell % cols / cols, Math.floor(cell / cols) / rows],
                pos   = world ? p.pos : transform(bone, p.pos[0], p.pos[1], p.pos[2]),
                vel   = world ? p.vel : rotate(bone, p.vel);

            uv.push(uv[0] + 1 / cols, uv[1] + 1 / rows);

            if (d.twinkle < 1 || d.twinkleMin != d.twinkleMax)
            {
                var n = Math.sin((Math.floor(p.age * (d.twinkleSpeed || 0)) + p.seed) * 78.233) * 43758.5453;
                n -= Math.floor(n);
                if (n > d.twinkle)
                    return;

                s *= (d.twinkleMin || 0) + ((d.twinkleMax || 0) - (d.twinkleMin || 0)) * n;
            }

            var w = scale[0] * s, h = scale[1] * s;

            if (d.flags & PART_HEAD)
            {
                var x = right, y = up, a = p.angle + p.spin * p.age;
                if (d.flags & PART_FLAT)
                {
                    x = norm(axis(bone, 0));
                    y = norm(axis(bone, 1));
                }
                else if (d.flags & PART_VELOCITY)
                {
                    x = norm(along(vel, dir, -dot(vel, dir)));
                    y = cross(dir, x);
                }

                var c  = Math.cos(a), sn = Math.sin(a),
                    r  = along([x[0] * c, x[1] * c, x[2] * c], y, sn),
                    u  = along([y[0] * c, y[1] * c, y[2] * c], x, -sn);

                pushQuad(out, along(along(pos, r, -w), u, h), along(along(pos, r, w), u, h), along(along(pos, r, w), u, -h), along(along(pos, r, -w), u, -h), uv, color);
            }

            if (d.flags & PART_TAIL)
            {
                var end  = along(pos, vel, -(d.flags & PART_TAIL_AGE ? Math.min(d.tail || 0, p.age) : d.tail || 0)),
                    side = norm(cross(vel, dir));

                pushQuad(out, along(pos, side, -w), along(pos, side, w), along(end, side, w), along(end, side, -w), uv, color);
            }
        });
    }

    // leaves an edge behind every now and then, the newest one follows the bone
    function stepRibbon(r, time, dt, bone)
    {
        var d = r.def;

        r.time  = time;
        r.edges = r.edges.filter(function (e)
        {
            e.age += dt;
            e.a[2] -= (d.gravity || 0) * dt;
            e.b[2] -= (d.gravity || 0) * dt;
            return e.age < d.life;
        });

        r.head = null;
        if (!trackValue(r.mesh, d.on, time, 1))
            return;

        var pos = transform(bone, d.pos[0], d.pos[1], d.pos[2]);
        r.head = { age: 0, a: along(pos, axis(bone, 1), trackValue(r.mesh, d.above, time, 0)), b: along(pos, axis(bone, 1), -trackValue(r.mesh, d.below, time, 0)) };

        r.due += dt * d.perSec;
        if (r.due >= 1 || !r.edges.length)
        {
            r.due %= 1;
            r.edges.push({ age: 0, a: r.head.a.slice(), b: r.head.b.slice() });
        }
    }

    function drawRibbon(r, out)
    {
        var d     = r.def,
            color = (d.rgb ? trackValues(r.mesh, d.rgb, r.time) : [1, 1, 1]).concat(trackValue(r.mesh, d.a, r.time, 0x7FFF) / 0x7FFF),
            edges = r.head ? r.edges.concat(r.head) : r.edges;

        for (var i = 1; i < edges.length; i++)
            pushQuad(out, edges[i].a, edges[i - 1].a, edges[i - 1].b, edges[i].b, [edges[i].age / d.life, 0, edges[i - 1].age / d.life, 1], color);
    }

    // Effect models of an item visual for the attachment points 0 to 4 of a weapon.
    // weapon: its part definition; enchant: SpellItemEnchantment.ID
    function visualParts(weapon, visual, enchant)
    {
        if (!visual && !enchant)
            return Promise.resolve([]);

        return cachedJSON('visuals').then(function (data)
        {
            // the visual of an enchantment replaces the one of the item, like in the viewer of Wowhead
            var models = data.visuals[data.enchants[enchant] || visual] || [];
            return Promise.all(models.map(function (key, i)
            {
                return key ? getMesh(key).then(function (mesh) { return { mesh: mesh, attach: i, on: weapon, effect: true }; }, function () { return null; }) : null;
            }));
        }).then(function (parts) { return parts.filter(Boolean); }, function () { return []; });
    }

    /* one WebGL context per canvas */

    function Viewer(canvas, opts)
    {
        var gl, prog, fxProg, loc = {}, fxLoc = {}, fallbackTex, fxBuffer,
            textures = {},                                  // texture key => [WebGL texture, number of uses]
            model  = null,
            cam    = { yaw: 0, pitch: 0.15, dist: 10 },
            drag   = null,
            frame  = 0,
            inView = true,
            still  = window.matchMedia && matchMedia('(prefers-reduced-motion: reduce)').matches,
            loadId = 0;

        function initGL()
        {
            gl = canvas.getContext('webgl', { alpha: false, antialias: true }) || canvas.getContext('experimental-webgl');
            if (!gl)
                return false;

            var link = function (vs, fs, attributes, uniforms, loc)
            {
                var p = gl.createProgram();
                [[gl.VERTEX_SHADER, vs], [gl.FRAGMENT_SHADER, fs]].forEach(function (src)
                {
                    var s = gl.createShader(src[0]);
                    gl.shaderSource(s, src[1]);
                    gl.compileShader(s);
                    gl.attachShader(p, s);
                });
                gl.linkProgram(p);
                if (!gl.getProgramParameter(p, gl.LINK_STATUS))
                    return null;

                attributes.forEach(function (n) { loc[n] = gl.getAttribLocation(p, n); });
                uniforms.forEach(function (n) { loc[n] = gl.getUniformLocation(p, n); });
                return p;
            };

            prog   = link(VS, FS, ['aPos', 'aNrm', 'aUv'], ['uMvp', 'uModel', 'uTex', 'uLight', 'uAlphaRef', 'uUnlit', 'uColor', 'uUvShift'], loc);
            fxProg = link(VS_FX, FS_FX, ['aPos', 'aUv', 'aColor'], ['uMvp', 'uTex', 'uAlphaRef'], fxLoc);
            if (!prog || !fxProg)
                return false;

            fxBuffer    = gl.createBuffer();
            fallbackTex = gl.createTexture();
            gl.bindTexture(gl.TEXTURE_2D, fallbackTex);
            gl.texImage2D(gl.TEXTURE_2D, 0, gl.RGBA, 1, 1, 0, gl.RGBA, gl.UNSIGNED_BYTE, new Uint8Array([150, 150, 150, 255]));

            return true;
        }

        // the same texture is shared by all parts; every call needs a releaseTexture()
        function useTexture(key)
        {
            if (textures[key])
            {
                textures[key][1]++;
                return textures[key][0];
            }

            var tex = gl.createTexture(), entry = textures[key] = [tex, 1];
            gl.bindTexture(gl.TEXTURE_2D, tex);
            gl.texImage2D(gl.TEXTURE_2D, 0, gl.RGBA, 1, 1, 0, gl.RGBA, gl.UNSIGNED_BYTE, new Uint8Array([150, 150, 150, 255]));

            loadImage(key).then(function (img)
            {
                if (!img || textures[key] != entry)         // deleted meanwhile; binding it fails and the upload would hit another texture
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
            });

            return tex;
        }

        function releaseTexture(key)
        {
            if (!--textures[key][1])
            {
                gl.deleteTexture(textures[key][0]);
                delete textures[key];
            }
        }

        function freeParts(parts)
        {
            parts.forEach(function (p)
            {
                p.buffers.forEach(function (b) { gl.deleteBuffer(b); });
                p.texKeys.forEach(releaseTexture);
                if (p.body)
                    gl.deleteTexture(p.body);
            });
        }

        function free()
        {
            ++loadId;
            if (!model)
                return;

            freeParts(model.parts);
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

        // Batches of a part definition with the texture key they need, null for the body texture and undefined for none
        function visibleBatches(def)
        {
            var mesh = def.mesh, tex = def.tex || {}, r = [];
            mesh.b.forEach(function (b)
            {
                if (def.geosets && !def.geosets[b.g])
                    return;

                var t = mesh.tex[b.t], key;
                if (t)
                    key = t.type == TEX_HARDCODED ? t.file : tex[t.type];

                // glow with a texture that was not extracted, would be a bright square
                if (t && t.type == TEX_HARDCODED && !key && b.b > BLEND_ALPHAKEY)
                    return;

                r.push([b, t && t.type == TEX_BODY && def.skin ? null : key || undefined]);
            });

            return r;
        }

        function textureKeys(def)
        {
            return visibleBatches(def).map(function (b) { return b[1]; }).concat((def.mesh.particles || []).concat(def.mesh.ribbons || []).map(function (e) { return e.tex; }))
                .filter(function (key, i, all) { return key && all.indexOf(key) == i; });
        }

        function createPart(def)
        {
            var mesh = def.mesh,
                p    = { mesh: mesh, rig: getRig(mesh), texKeys: [], skin: null, body: null };

            p.pos = new Float32Array(mesh.v);
            p.nrm = new Float32Array(mesh.n);

            p.buffers = [p.pos, p.nrm, new Float32Array(mesh.uv), new Uint16Array(mesh.i)].map(function (data, i)
            {
                var target = i == 3 ? gl.ELEMENT_ARRAY_BUFFER : gl.ARRAY_BUFFER,
                    b      = gl.createBuffer();
                gl.bindBuffer(target, b);
                gl.bufferData(target, data, p.rig && i < 2 ? gl.DYNAMIC_DRAW : gl.STATIC_DRAW);
                return b;
            });

            p.emitters = (mesh.particles || []).map(function (e) { return { mesh: mesh, def: e, list: [], due: Math.random() }; });
            p.ribbons  = (mesh.ribbons || []).map(function (r) { return { mesh: mesh, def: r, edges: [], due: 0 }; });

            return p;
        }

        // Sets what can change while the mesh stays. The fields of a definition:
        // geosets: ids of the submeshes to draw, all without it
        // skin: canvas with the composited body texture of a character
        // attach: attachment point on the part of the definition in on, without it on the first part
        // hold: [right hand, left hand] holds something
        // effect: belongs to an item visual
        function applyDef(p, def)
        {
            var oldKeys = p.texKeys, seen = {}, moving = function (tr) { return tr && tr[1].length > 1; };

            p.attach  = def.attach;
            p.hold    = def.hold;
            p.texKeys = textureKeys(def);
            p.batches = [];
            p.verts   = [];
            p.posed   = false;
            p.moves   = !!(p.rig && p.rig.moves || p.emitters.length || p.ribbons.length);

            var texByKey = {};
            p.texKeys.forEach(function (key) { texByKey[key] = useTexture(key); });
            oldKeys.forEach(releaseTexture);
            p.emitters.concat(p.ribbons).forEach(function (e) { e.tex = texByKey[e.def.tex]; });

            if (p.skin != def.skin)
            {
                if (p.body)
                    gl.deleteTexture(p.body);
                p.skin = def.skin;
                p.body = def.skin ? textureFromCanvas(def.skin) : null;
            }

            visibleBatches(def).forEach(function (vb)
            {
                var b = vb[0];
                p.batches.push({
                    start: b.s,
                    count: b.c,
                    blend: b.b,
                    flags: b.f,
                    order: (b.b > BLEND_ALPHAKEY ? 1000 : 0) + b.p * 10 + b.l,
                    tex:   vb[1] === null ? p.body : texByKey[vb[1]] || fallbackTex,
                    rgb:   b.rgb,
                    alpha: b.a || [],
                    uv:    b.uv
                });
                p.moves = p.moves || moving(b.rgb) || moving(b.uv) || (b.a || []).some(moving);

                for (var i = b.s; i < b.s + b.c; i++)
                    if (!seen[p.mesh.i[i]])
                    {
                        seen[p.mesh.i[i]] = 1;
                        p.verts.push(p.mesh.i[i]);
                    }
            });

            p.batches.sort(function (a, b) { return a.order - b.order; });
        }

        // parts with the same key can be reused
        function partKey(def)
        {
            return def.attach == null ? def.mesh.key : [def.mesh.key, def.attach, JSON.stringify(def.tex || {}), def.on ? partKey(def.on) : ''].join('|');
        }

        // moves all parts to their pose at a time in ms
        function animate(parts, root, time, view)
        {
            parts.forEach(function (p)
            {
                p.world = root;
                if (p.on)
                {
                    var att = p.on.mesh.att[p.attach],
                        at  = p.on.bones[att[0]],
                        o   = transform(at, att[1][0], att[1][1], att[1][2]);
                    p.world = combine(p.on.world, at.slice(0, 9).concat(o));
                }

                if (!p.rig || p.posed && !p.rig.moves && !p.rig.faces)
                    return;

                // billboards need the view direction as seen from the part
                var v = norm([dot(view, axis(p.world, 0)), dot(view, axis(p.world, 1)), dot(view, axis(p.world, 2))]),
                    b = pose(p.rig, time, v, p.hold);

                p.bones = b;
                skin(p.mesh, b, p.verts, p.pos, p.nrm);
                p.posed = true;

                [p.pos, p.nrm].forEach(function (data, i)
                {
                    gl.bindBuffer(gl.ARRAY_BUFFER, p.buffers[i]);
                    gl.bufferSubData(gl.ARRAY_BUFFER, 0, data);
                });
            });
        }

        // moves the particles and ribbons of all parts on; time in ms, dt in seconds
        function stepEffects(parts, time, dt)
        {
            parts.forEach(function (p)
            {
                p.emitters.forEach(function (e) { stepEmitter(e, time, dt, combine(p.world, p.bones[e.def.bone]), model.share); });
                p.ribbons.forEach(function (r) { stepRibbon(r, time, dt, combine(p.world, p.bones[r.def.bone])); });
            });
        }

        // Parts of the shown model that are still needed stay as they are, so a change of equipment is not visible on the rest.
        // defs: see applyDef(); the first one carries the others
        // upright: item models lie along +x (blade, handle); stand them up so they fill the tall canvas
        function build(defs, upright, yaw, keepView)
        {
            var bx    = sub(defs[0].mesh.box[1], defs[0].mesh.box[0]),
                old   = model,
                spare = old ? old.parts.map(function (p) { return p; }) : [],
                fresh = [],
                parts = [],
                byDef = new Map();

            defs.forEach(function (def, i)
            {
                var on = i ? byDef.get(def.on || defs[0]) : null;
                if (i && (!on || !on.mesh.att || !on.mesh.att[def.attach]))
                    return;

                var key = partKey(def),
                    p   = spare.find(function (s) { return s.key == key; });

                if (p)
                    spare.splice(spare.indexOf(p), 1);
                else
                    fresh.push(p = createPart(def));

                p.key    = key;
                p.on     = on;
                p.effect = def.effect;
                applyDef(p, def);
                byDef.set(def, p);
                parts.push(p);
            });

            freeParts(spare);

            if (!parts[0].batches.length && !parts[0].emitters.length)
            {
                freeParts(parts);
                model = null;
                return;
            }

            upright  = upright && bx[0] > bx[1] && bx[0] > bx[2];
            keepView = keepView && old && old.parts[0] == parts[0];

            var load = 0;
            parts.forEach(function (p) { p.emitters.forEach(function (e) { load += emitterLoad(e.def); }); });

            var m = model = {
                parts: parts,
                root:  upright ? [0, 0, 1,  0, 1, 0,  -1, 0, 0,  0, 0, 0] : IDENTITY,
                moves: parts.some(function (p) { return p.moves; }),
                faces: parts.some(function (p) { return p.rig && p.rig.faces; }),
                share: Math.min(1, MAX_PARTICLES / (load || 1)),
                start: keepView ? old.start : 0,
                last:  keepView ? old.last : 0
            };

            animate(parts, m.root, keepView ? m.time = old.time : m.time = 0, keepView ? viewDir() : [1, 0, 0]);

            // start with the particles that would be there if they had been emitted all the time
            fresh.forEach(function (p)
            {
                var life = p.emitters.reduce(function (n, e) { return Math.max(n, Math.max.apply(null, e.def.life[2])); }, 0);
                for (var t = -Math.min(life, MAX_WARMUP); t < 0; t += MAX_STEP / 2)
                    p.emitters.forEach(function (e) { stepEmitter(e, Math.max(0, m.time + t * 1000), MAX_STEP / 2, combine(p.world, p.bones[e.def.bone]), m.share); });
            });

            redraw();

            if (keepView)
            {
                m.center = old.center;
                m.radius = old.radius;
                return;
            }

            // frame only what is drawn; hidden geosets can stick out far
            var min    = [Infinity, Infinity, Infinity],
                max    = [-Infinity, -Infinity, -Infinity],
                points = parts.map(function (p)
                {
                    var list = [], box = p.mesh.box;
                    if (!p.effect)
                        p.verts.forEach(function (v) { list.push([p.pos[v * 3], p.pos[v * 3 + 1], p.pos[v * 3 + 2]]); });

                    if (p == parts[0] && !list.length)      // consists only of particles
                        for (var i = 0; i < 8; i++)
                            list.push([box[i & 1][0], box[i >> 1 & 1][1], box[i >> 2][2]]);

                    return list.map(function (v)
                    {
                        var at = transform(p.world, v[0], v[1], v[2]);
                        for (var j = 0; j < 3; j++)
                        {
                            min[j] = Math.min(min[j], at[j]);
                            max[j] = Math.max(max[j], at[j]);
                        }

                        return at;
                    });
                }),
                ext    = sub(max, min);

            m.center = [(min[0] + max[0]) / 2, (min[1] + max[1]) / 2, (min[2] + max[2]) / 2];
            m.radius = Math.max(0.1, Math.sqrt(dot(ext, ext)) / 2);

            cam.yaw   = yaw != null ? yaw : (upright ? Math.PI / 2 : 0); // blades and axe heads face the side
            cam.pitch = 0.15;
            cam.dist  = 0;

            // the model itself has to fit from all sides, what it holds only in the first view
            var dir   = viewDir(),
                right = norm(cross([0, 0, 1], dir)),
                up    = cross(dir, right),
                tanV  = Math.tan(FOV / 2),
                tanH  = tanV * canvas.width / canvas.height;

            points.forEach(function (list, i)
            {
                list.forEach(function (at)
                {
                    var d = sub(at, m.center),
                        w = i ? Math.abs(dot(d, right)) : Math.sqrt(d[0] * d[0] + d[1] * d[1]);
                    cam.dist = Math.max(cam.dist, (i ? dot(d, dir) : 0) + Math.max(w / tanH, Math.abs(dot(d, up)) / tanV));
                });
            });
            cam.dist = Math.max(cam.dist, m.radius) * (opts.zoom || 1.1);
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

        // from the model to the camera
        function viewDir()
        {
            var cp = Math.cos(cam.pitch);
            return [cp * Math.cos(cam.yaw), cp * Math.sin(cam.yaw), Math.sin(cam.pitch)];
        }

        function drawEffects(vp, dir)
        {
            var out   = [], runs = [],
                right = norm(cross([0, 0, 1], dir)),
                up    = cross(dir, right),
                add   = function (e, write)
                {
                    var first = out.length / PART_VERTEX;
                    write();
                    if (out.length / PART_VERTEX > first)
                        runs.push([first, out.length / PART_VERTEX - first, e]);
                };

            model.parts.forEach(function (p)
            {
                p.emitters.forEach(function (e) { add(e, function () { drawEmitter(e, out, dir, right, up); }); });
                p.ribbons.forEach(function (r) { add(r, function () { drawRibbon(r, out); }); });
            });

            if (!runs.length)
                return;

            gl.useProgram(fxProg);
            gl.uniformMatrix4fv(fxLoc.uMvp, false, new Float32Array(vp));
            gl.uniform1i(fxLoc.uTex, 0);
            gl.bindBuffer(gl.ARRAY_BUFFER, fxBuffer);
            gl.bufferData(gl.ARRAY_BUFFER, new Float32Array(out), gl.DYNAMIC_DRAW);
            [['aPos', 3, 0], ['aUv', 2, 3], ['aColor', 4, 5]].forEach(function (a)
            {
                gl.enableVertexAttribArray(fxLoc[a[0]]);
                gl.vertexAttribPointer(fxLoc[a[0]], a[1], gl.FLOAT, false, PART_VERTEX * 4, a[2] * 4);
            });
            gl.disable(gl.CULL_FACE);

            runs.forEach(function (r)
            {
                var blend = r[2].def.blend;
                setBlend(blend);
                gl.depthMask(false);
                gl.uniform1f(fxLoc.uAlphaRef, blend == BLEND_ALPHAKEY ? 0.5 : 0);
                gl.bindTexture(gl.TEXTURE_2D, r[2].tex);
                gl.drawArrays(gl.TRIANGLES, r[0], r[1]);
            });
        }

        function draw(now)
        {
            frame = 0;

            gl.viewport(0, 0, canvas.width, canvas.height);
            gl.clearColor(0.08, 0.08, 0.08, 1);
            gl.clear(gl.COLOR_BUFFER_BIT | gl.DEPTH_BUFFER_BIT);

            if (!model)
                return;

            var c    = model.center,
                dir  = viewDir(),
                eye  = [c[0] + dir[0] * cam.dist, c[1] + dir[1] * cam.dist, c[2] + dir[2] * cam.dist],
                vp   = mul(perspective(FOV, canvas.width / canvas.height, cam.dist / 100, cam.dist + model.radius * 4), lookAt(eye, c, [0, 0, 1])),
                play = model.moves && !still;

            model.start = model.start || now;
            model.time  = play ? now - model.start : 0;
            if (play || model.faces)
                animate(model.parts, model.root, model.time, dir);
            if (play)
                stepEffects(model.parts, model.time, Math.min(MAX_STEP, (now - (model.last || now)) / 1000));
            model.last = now;

            gl.useProgram(prog);
            gl.enable(gl.DEPTH_TEST);
            gl.uniform3fv(loc.uLight, norm([dir[0] + 0.3, dir[1] - 0.5, dir[2] + 0.8]));
            gl.uniform1i(loc.uTex, 0);
            gl.activeTexture(gl.TEXTURE0);

            // solid surfaces of all parts first, as transparent ones do not write depth
            [false, true].forEach(function (transparent)
            {
                model.parts.forEach(function (p)
                {
                    var batches = p.batches.filter(function (b) { return b.blend > BLEND_ALPHAKEY == transparent; });
                    if (!batches.length)
                        return;

                    var world = toMat4(p.world);
                    gl.uniformMatrix4fv(loc.uMvp, false, new Float32Array(mul(vp, world)));
                    gl.uniformMatrix4fv(loc.uModel, false, new Float32Array(world));

                    [['aPos', 3], ['aNrm', 3], ['aUv', 2]].forEach(function (a, i)
                    {
                        gl.bindBuffer(gl.ARRAY_BUFFER, p.buffers[i]);
                        gl.enableVertexAttribArray(loc[a[0]]);
                        gl.vertexAttribPointer(loc[a[0]], a[1], gl.FLOAT, false, 0, 0);
                    });
                    gl.bindBuffer(gl.ELEMENT_ARRAY_BUFFER, p.buffers[3]);

                    batches.forEach(function (b)
                    {
                        var rgb   = b.rgb ? trackValues(p.mesh, b.rgb, model.time) : [1, 1, 1],
                            shift = b.uv  ? trackValues(p.mesh, b.uv,  model.time) : [0, 0],
                            alpha = b.alpha.reduce(function (a, tr) { return a * trackValue(p.mesh, tr, model.time, 0) / 0x7FFF; }, 1);

                        if (alpha <= 0)
                            return;

                        setBlend(b.blend);
                        gl.uniform4f(loc.uColor, rgb[0], rgb[1], rgb[2], alpha);
                        gl.uniform2f(loc.uUvShift, shift[0], shift[1]);
                        gl[b.flags & MAT_TWO_SIDED ? 'disable' : 'enable'](gl.CULL_FACE);
                        gl.uniform1f(loc.uAlphaRef, b.blend == BLEND_ALPHAKEY ? 0.878 : (b.blend == BLEND_OPAQUE ? -1 : 0.004));
                        gl.uniform1f(loc.uUnlit, b.flags & MAT_UNLIT ? 1 : 0);
                        gl.bindTexture(gl.TEXTURE_2D, b.tex);
                        gl.drawElements(gl.TRIANGLES, b.count, gl.UNSIGNED_SHORT, b.start * 2);
                    });
                });
            });

            drawEffects(vp, dir);
            gl.depthMask(true);

            if (play && inView)
                redraw();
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

        // nothing to animate while scrolled out of view
        if (ok && 'IntersectionObserver' in window)
        {
            new IntersectionObserver(function (entries)
            {
                inView = entries[entries.length - 1].isIntersecting;
                if (inView)
                    redraw();
            }).observe(canvas);
        }

        // Shows the messages while getDefs() loads. keep: leave the old model visible until the new one is complete
        // getDefs: resolves with the arguments for build(); resolves true when the model is shown
        function show(getDefs, keep)
        {
            keep = keep && !!model;
            if (keep)
                ++loadId;
            else
            {
                free();
                redraw();
            }

            if (!ok)
            {
                opts.message(LANG.message_nowebgl);
                return Promise.resolve(false);
            }

            var id = loadId;
            if (!keep)
                opts.message(LANG.tooltip_loading);

            return getDefs().then(function (r)
            {
                return keep && id == loadId ? Promise.all([].concat.apply([], r[0].map(textureKeys)).map(loadImage)).then(function () { return r; }) : r;
            }).then(function (r)
            {
                if (id != loadId)
                    return false;

                build(r[0], r[1], r[2], r[3]);
                opts.message(model ? null : LANG.message_no3dmodel);
                return !!model;
            }).catch(function ()
            {
                if (id == loadId)
                {
                    free();
                    redraw();
                    opts.message(LANG.message_no3dmodel);
                }
                return false;
            });
        }

        var lastSkin = null;                                // [what is on it, promise of the canvas]

        // Body texture of a character: skin, face, facial hair, scalp, underwear and the worn items painted into their regions.
        // Resolves with null when the skin is missing.
        function compositeSkin(look, items, sex, skirt)
        {
            var paint = [[look.face[0], RG_FACE_LOWER], [look.face[1], RG_FACE_UPPER], [look.beard[0], RG_FACE_LOWER], [look.beard[1], RG_FACE_UPPER],
                         [look.scalp[0], RG_FACE_LOWER], [look.scalp[1], RG_FACE_UPPER], [look.skin[2], REGIONS[RG_LEG_UPPER]], [look.skin[3], REGIONS[RG_TORSO_UPPER]]];

            (skirt ? LAYERS_SKIRT : LAYERS).forEach(function (slot)
            {
                var regions = items[slot] && items[slot].wear ? items[slot].wear.regions : {};
                for (var i in regions)
                    paint.push([regions[i][sex] || regions[i][sex ? 0 : 1], REGIONS[i]]);
            });

            // the same canvas again when nothing on it changes
            var key = JSON.stringify([look.skin[0], paint]);
            if (lastSkin && lastSkin[0] == key)
                return lastSkin[1];

            var res = Promise.all([look.skin[0]].concat(paint.map(function (p) { return p[0]; })).map(function (k) { return k ? loadImage(k) : null; })).then(function (imgs)
            {
                if (!imgs[0])
                    return null;

                var c   = document.createElement('canvas'),
                    ctx = c.getContext('2d'),
                    f   = imgs[0].width / 256;

                c.width  = imgs[0].width;
                c.height = imgs[0].height;
                ctx.drawImage(imgs[0], 0, 0);
                paint.forEach(function (p, i)
                {
                    if (imgs[i + 1])
                        ctx.drawImage(imgs[i + 1], p[1][0] * f, p[1][1] * f, p[1][2] * f, p[1][3] * f);
                });

                return c;
            });

            lastSkin = [key, res];
            return res;
        }

        // textures and geosets of a character; opt: [skin color, face, hair style, hair color, facial features]
        function resolveLook(chr, opt, cls)
        {
            var pick = function (o, k) { return o && (o[k] || o[Object.keys(o)[0]]); },
                hair = chr.hair[opt[2]],
                r    = { geosets: [] };

            // first style with a texture: the first one altogether is bald for some races
            var full = null;
            for (var i in chr.hair)
                if (!full && (pick(chr.hair[i].tex, opt[3]) || [])[0])
                    full = chr.hair[i];

            hair = hair || full;

            var feat = pick(chr.facial, opt[4]) || { geosets: [], tex: [] },
                hTex = pick(hair && hair.tex, opt[3]) || [];

            r.skin  = pick(chr.skins, opt[0]) || [];
            r.face  = pick(pick(chr.faces, opt[1]), opt[0]) || [];
            r.beard = pick(feat.tex, opt[3]) || [];
            r.hair  = hTex[0] || full && pick(full.tex, opt[3])[0];     // beards use it even if the head is bald
            r.scalp = [hTex[1], hTex[2]];

            r.geosets = [hair ? hair.geoset : 1].concat(feat.geosets);
            if (cls == CLASS_DK)
                r.geosets.push(1703);                       // blue eyes

            return r;
        }

        // part definitions of everything worn that has a model of its own, except the character itself
        function equipment(equip, items, race, sex)
        {
            var res = [], hold = [false, false];

            var add = function (src, mesh, attach, visual, enchant)
            {
                if (mesh && attach != null)
                    res.push(getMesh(mesh).then(function (m)
                    {
                        var def = { mesh: m, tex: src.tex, attach: attach };
                        return visualParts(def, visual, enchant).then(function (effects) { return [def].concat(effects); });
                    }, function () { return []; }));
            };

            equip.forEach(function (e, i)
            {
                var slot = e[0], item = items[i];
                if (!item)
                    return;

                if (slot == 1 && item.head)
                    add(item, item.head[race + '-' + sex], ATT_HEAD);
                else if (slot == 3)
                {
                    add(item, item.mesh, item.right === true ? ATT_SHOULDER_R : ATT_SHOULDER_L, item.visual);
                    if (item.right && item.right !== true)
                        add(item.right, item.right.mesh, ATT_SHOULDER_R, item.visual);
                }
                else if (slot in HELD_AT)
                {
                    var at = HELD_AT[slot];
                    if (e[2] != null)
                        at = SHEATHED_AT[e[2]] && SHEATHED_AT[e[2]][slot == 22 ? 1 : 0];
                    else if (item.mesh && at)
                        hold[at - 1] = true;

                    add(item, item.mesh, at, item.visual, e[3]);
                }
            });

            return Promise.all(res).then(function (parts) { return [[].concat.apply([], parts), hold]; });
        }

        // equip: [[inventory type, ItemDisplayInfo.ID, sheathe type if put away, SpellItemEnchantment.ID]]
        function loadItems(equip)
        {
            return Promise.all(equip.map(function (e)
            {
                return cachedJSON('item/' + e[1]).catch(function () { return null; });
            }));
        }

        // chr: race, sex, cls, look: see resolveLook(), equip: see loadItems()
        // body: files of an NPC, with its own mesh and perhaps a finished body texture
        function dress(chr, body)
        {
            var paint = !body || body.look;

            return Promise.all([paint ? getChar(chr.race, chr.sex) : null, loadItems(chr.equip)]).then(function (res)
            {
                var items = {}, hide = null;
                chr.equip.forEach(function (e, i)
                {
                    if (!res[1][i])
                        return;

                    items[e[0]] = res[1][i];
                    if (e[0] == 1 && res[1][i].hide)
                        hide = res[1][i].hide[chr.sex];
                });

                var look  = paint ? resolveLook(res[0], chr.look, chr.cls) : null,
                    worn  = wornGeosets(items),
                    legs  = items[7] && items[7].wear;

                return Promise.all([
                    getMesh(body ? body.mesh : res[0].mesh),
                    paint ? compositeSkin(look, items, chr.sex, legs && legs.geosets[2]) : null,
                    equipment(chr.equip, res[1], chr.race, chr.sex)
                ]).then(function (r)
                {
                    var tex = {};
                    if (body)
                        for (var t in body.tex)
                            tex[t] = body.tex[t];

                    if (look)
                    {
                        tex[TEX_HAIR] = tex[TEX_HAIR] || look.hair;
                        tex[TEX_FUR]  = tex[TEX_FUR] || look.skin[1];
                    }

                    if (items[16] && items[16].wear)
                        tex[TEX_CAPE] = items[16].wear.cape;

                    return [{
                        mesh:    r[0],
                        tex:     tex,
                        skin:    r[1],
                        hold:    r[2][1],
                        geosets: visibleGeosets(r[0], body ? body.geosets : look.geosets, worn, hide, chr.race)
                    }].concat(r[2][0]);
                });
            });
        }

        // NPC or object page; equip: weapons of an NPC, see loadItems()
        this.load = function (kind, displayId, equip)
        {
            return show(function ()
            {
                return cachedJSON(kind + '/' + displayId).then(function (disp)
                {
                    equip = equip || [];

                    if (disp.geosets)
                        return dress({ race: disp.race, sex: disp.sex, look: disp.look, equip: (disp.worn || []).concat(equip) }, disp);

                    return Promise.all([getMesh(disp.mesh), loadItems(equip).then(function (items) { return equipment(equip, items); })]).then(function (r)
                    {
                        return [{ mesh: r[0], tex: disp.tex, hold: r[1][1] }].concat(r[1][0]);
                    });
                }).then(function (defs) { return [defs, false, kind == 'npc' ? YAW_CHARACTER : 0]; });
            });
        };

        // item page: the item's own model, or the item worn by a character for armor slots
        this.loadItem = function (displayId, slot, race, sex)
        {
            return show(function ()
            {
                return cachedJSON('item/' + displayId).then(function (item)
                {
                    if (item.wear && WORN_SLOTS.indexOf(slot) != -1)
                        return dress({ race: race, sex: sex, look: [0, 0, -1, 0, 0], equip: [[slot, displayId]] }).then(function (defs)
                        {
                            return [defs, false, slot == 16 ? Math.PI : null];  // capes hang on the back
                        });

                    if (!item.mesh)
                        throw new Error('no model');

                    return getMesh(item.mesh).then(function (mesh)
                    {
                        var def = { mesh: mesh, tex: item.tex };
                        return visualParts(def, item.visual).then(function (effects) { return [[def].concat(effects), true]; });
                    });
                });
            });
        };

        // player character, see dress(); keep: change the shown one in place, with the same view
        this.loadCharacter = function (chr, keep)
        {
            return show(function () { return dress(chr).then(function (defs) { return [defs, false, YAW_CHARACTER, keep]; }); }, keep);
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
                viewer.load(KINDS[cfg.type], cfg.displayId, cfg.equip).then(onDone);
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

    /* character in the profiler */

    var charViewer = null, charKey;                         // charKey: race and sex the camera was last set up for

    // chr: race, sex, cls (class), look [skin color, face, hair style, hair color, facial features], equip: see Viewer.loadItems()
    ModelViewer.showCharacter = function (dest, chr)
    {
        if (!charViewer)
        {
            var w      = dest.parentNode.offsetWidth  || 275,
                h      = dest.parentNode.offsetHeight || 345,
                dpr    = window.devicePixelRatio || 1,
                canvas = $('<canvas/>', { attr: { width: Math.round(w * dpr), height: Math.round(h * dpr) }, css: { display: 'block', width: w + 'px', height: h + 'px', cursor: 'move', 'touch-action': 'pan-y' } })[0],
                msg    = $('<div/>', { css: { position: 'absolute', left: 0, right: 0, top: '45%', 'text-align': 'center', color: '#ccc', 'font-size': '11px' } });

            $(dest).empty().append(canvas, msg);
            charViewer = new Viewer(canvas, { wheel: true, message: function (t) { msg.text(t || '').toggle(!!t); } });
        }

        var key = chr.race + '-' + chr.sex;
        charViewer.loadCharacter(chr, key == charKey).then(function (shown) { if (shown) charKey = key; });
    };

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
            lbViewer.load(KINDS[opt.type], opt.displayId, opt.equip);
    }

    ModelViewer.show = function (opt)
    {
        // item sets need several items on a character model, which the converter does not produce
        if (!opt || !opt.displayId || !KINDS[opt.type])
            return;

        Lightbox.show('modelviewer3d', { onShow: onShow, onHide: function () { if (lbViewer) lbViewer.free(); } }, opt);
    };
})();

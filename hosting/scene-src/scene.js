// Orion Hosting: the little block island on the home page.
//
// A floating island built from cubes (grass, dirt, stone, a few ores underneath), with trees,
// a pond, a path, lanterns and a small house with lit windows and a roof in the Orion purple.
// It turns slowly, bobs a little, and can be dragged round with the mouse or a finger.
// It is drawn small and scaled up without smoothing, so it looks like pixel art.
//
// This file is the source. The page loads the built copy, public/scene.js, which has
// three.js packed into it (see BUILD.txt next to this file).
//
// The drawing covers the whole top part of the page (#island), so the clouds can drift behind
// the headline. The island itself is put where the empty box #island-spot is.

import {
    AmbientLight, BoxGeometry, Color, DirectionalLight, Group, HemisphereLight, InstancedMesh,
    Matrix4, Mesh, MeshBasicMaterial, MeshLambertMaterial, OrthographicCamera, PointLight, Scene,
    Vector3, WebGLRenderer,
} from 'three';

const host = document.getElementById('island');
const spot = document.getElementById('island-spot');
const VIEW = 9.7;                      // how much room the island gets inside its box

function start() {
    const canvas = document.createElement('canvas');
    canvas.setAttribute('aria-hidden', 'true');
    host.appendChild(canvas);

    const renderer = new WebGLRenderer({ canvas, alpha: true, antialias: false, powerPreference: 'low-power' });
    renderer.setClearColor(0x000000, 0);

    const scene = new Scene();
    const camera = new OrthographicCamera(-10, 10, 10, -10, 0.1, 200);
    camera.position.set(26, 20, 26);
    camera.lookAt(0, 0.5, 0);

    // Night light: cool from the sky, a pale moon from the upper right (so the top of every cube is
    // brightest, one side is lit and the other is in shade), warm lamps by the house.
    scene.add(new HemisphereLight(0xcfc9ff, 0x4a3670, 1.05));
    scene.add(new AmbientLight(0x8a82d8, 0.6));
    const moon = new DirectionalLight(0xfff1d6, 3.1);
    moon.position.set(9, 15, 3);
    scene.add(moon);

    const island = new Group();
    scene.add(island);

    // ---- which cube is where
    const cells = new Map();            // "x,y,z" -> colour
    const glow = [];                    // cubes that shine by themselves: [x, y, z, colour, size]
    const small = [];                   // small cubes (flowers): [x, y, z, colour, size]
    const key = (x, y, z) => x + ',' + y + ',' + z;
    const put = (x, y, z, colour) => cells.set(key(x, y, z), colour);
    const rand = (x, y, z) => {         // the same "random" number for the same place, every time
        const n = Math.sin(x * 127.1 + y * 311.7 + z * 74.7) * 43758.5453;
        return n - Math.floor(n);
    };

    const GRASS = [0x62c24c, 0x57b544, 0x6dcb55];
    const DIRT = [0x8a5a3a, 0x7c5033];
    const STONE = [0x8d8fa3, 0x7f8196, 0x9a9cb0];
    const R = 6.3;
    const top = new Map();              // "x,z" -> height of the ground there

    const ground = (x, z) => {
        const r = Math.hypot(x, z) + (rand(x, 0, z) - 0.5) * 1.1;
        if (r > R) return null;
        let h = 1 + Math.round(1.25 * Math.sin(x * 0.55 + 0.8) * Math.cos(z * 0.5 - 0.4) + 0.9 * Math.cos((x + z) * 0.33));
        h = Math.max(0, Math.min(3, h));
        const under = Math.max(1, Math.round((R - r) * 1.2 + rand(z, 1, x) * 1.6));
        return { h, under };
    };

    // the house stands on a flat patch; the pond lies a little lower
    const HOUSE = { x: -2, z: 1, y: 2 };
    const inHouse = (x, z) => Math.abs(x - HOUSE.x) <= 2 && Math.abs(z - HOUSE.z) <= 2;
    const inPond = (x, z) => Math.hypot(x - 3.2, z + 2.6) < 1.75;

    for (let x = -7; x <= 7; x++) {
        for (let z = -7; z <= 7; z++) {
            const g = ground(x, z);
            if (!g) continue;
            let h = g.h;
            if (inHouse(x, z)) h = HOUSE.y;
            if (inPond(x, z)) h = 1;
            top.set(x + ',' + z, h);
            for (let y = -g.under; y <= h; y++) {
                let colour;
                if (y === h) colour = inPond(x, z) ? 0x3f8fe0 : GRASS[Math.floor(rand(x, y, z) * 3)];
                else if (y >= h - 2 && y >= -1) colour = DIRT[Math.floor(rand(x, y, z) * 2)];
                else {
                    const o = rand(x * 3, y * 5, z * 7);
                    colour = o < 0.05 ? 0x4fd6e0 : o < 0.09 ? 0xf5c542 : o < 0.12 ? 0xe5484d : STONE[Math.floor(rand(x, y, z) * 3)];
                }
                put(x, y, z, colour);
            }
        }
    }
    // sand round the pond
    for (let x = -7; x <= 7; x++) {
        for (let z = -7; z <= 7; z++) {
            const h = top.get(x + ',' + z);
            if (h === undefined || inPond(x, z) || inHouse(x, z)) continue;
            if (Math.hypot(x - 3.2, z + 2.6) < 2.6 && h <= 2) put(x, h, z, 0xe2cf95);
        }
    }

    // ---- the house: plank walls, log corners, a door, lit windows, a stepped purple roof
    const hx = HOUSE.x, hz = HOUSE.z, hy = HOUSE.y;
    for (let y = 1; y <= 3; y++) {
        for (let dx = -1; dx <= 1; dx++) {
            for (let dz = -1; dz <= 1; dz++) {
                if (dx === 0 && dz === 0) continue;
                const corner = Math.abs(dx) === 1 && Math.abs(dz) === 1;
                put(hx + dx, hy + y, hz + dz, corner ? 0x6b4a2e : (y + dx + dz) % 2 ? 0xc79358 : 0xb98549);
            }
        }
    }
    cells.delete(key(hx, hy + 1, hz + 1));                  // doorway, facing the path
    cells.delete(key(hx, hy + 2, hz + 1));
    put(hx, hy + 1, hz, 0x3a2a1c);
    cells.delete(key(hx + 1, hy + 2, hz));                  // windows
    cells.delete(key(hx - 1, hy + 2, hz));
    cells.delete(key(hx, hy + 2, hz - 1));
    glow.push([hx + 1, hy + 2, hz, 0xffd27a, 0.92], [hx - 1, hy + 2, hz, 0xffd27a, 0.92], [hx, hy + 2, hz - 1, 0xffd27a, 0.92], [hx, hy + 2, hz + 0.72, 0xffb45a, 0.5]);
    const ROOF = [0x8b5cf6, 0x7c4fe6];
    for (let step = 0; step < 3; step++) {
        const w = 2 - step;
        for (let dx = -w; dx <= w; dx++) {
            for (let dz = -w; dz <= w; dz++) {
                if (step < 2 && Math.abs(dx) < w && Math.abs(dz) < w) continue;
                put(hx + dx, hy + 4 + step, hz + dz, ROOF[(dx + dz + step) & 1]);
            }
        }
    }
    put(hx + 1, hy + 5, hz - 1, 0x6a6c80);                  // chimney
    put(hx + 1, hy + 6, hz - 1, 0x6a6c80);

    // ---- a path from the door to the edge, with two lanterns
    for (let z = hz + 2; z <= 6; z++) {
        const h = top.get(hx + ',' + z);
        if (h === undefined) break;
        put(hx, h, z, 0xd9c28a);
    }
    const lantern = (x, z) => {
        const h = top.get(x + ',' + z);
        if (h === undefined) return;
        small.push([x, h + 0.75, z, 0x4a3524, 0.28, 1.5]);
        glow.push([x, h + 1.72, z, 0xffb45a, 0.46]);
    };
    lantern(hx + 1, hz + 3);
    lantern(hx - 1, hz + 5);

    // ---- trees
    const tree = (x, z, tall, leaves) => {
        const h = top.get(x + ',' + z);
        if (h === undefined) return;
        for (let y = 1; y <= tall; y++) put(x, h + y, z, 0x6b4a2e);
        const cy = h + tall;
        for (let dx = -1; dx <= 1; dx++) {
            for (let dz = -1; dz <= 1; dz++) {
                for (let dy = 0; dy <= 1; dy++) {
                    if (dy === 1 && Math.abs(dx) === 1 && Math.abs(dz) === 1) continue;
                    if (dx === 0 && dz === 0 && dy === 0) continue;
                    put(x + dx, cy + dy, z + dz, leaves[Math.floor(rand(x + dx, cy + dy, z + dz) * leaves.length)]);
                }
            }
        }
        put(x, cy + 2, z, leaves[0]);
    };
    tree(3, 3, 3, [0x2f9a4b, 0x3bae58, 0x268a41]);
    tree(-4, -3, 4, [0x2f9a4b, 0x3bae58]);
    tree(1, -5, 3, [0xf29ac0, 0xe57fae, 0xf7b3d0]);         // one in blossom
    tree(5, 0, 2, [0x3bae58, 0x2f9a4b]);

    // ---- flowers and a few pumpkins
    for (let x = -6; x <= 6; x++) {
        for (let z = -6; z <= 6; z++) {
            const h = top.get(x + ',' + z);
            if (h === undefined || inHouse(x, z) || inPond(x, z) || cells.has(key(x, h + 1, z))) continue;
            const r = rand(x * 9, 3, z * 4);
            if (r < 0.07) small.push([x, h + 0.66, z, [0xff6b81, 0xffe066, 0xffffff, 0xb08cff][Math.floor(r * 57) % 4], 0.3, 1]);
        }
    }

    // ---- a small rock floating next to the island
    for (const [x, y, z, c] of [[8, 3, -5, 0x62c24c], [9, 3, -5, 0x57b544], [8, 3, -6, 0x6dcb55], [8, 2, -5, 0x8a5a3a], [9, 2, -5, 0x8d8fa3], [8, 1, -5, 0x7f8196], [8, 2, -6, 0x4fd6e0]]) put(x, y, z, c);

    // ---- build it: only cubes that can be seen get drawn
    const box = new BoxGeometry(1, 1, 1);
    const seen = [];
    for (const [k, colour] of cells) {
        const [x, y, z] = k.split(',').map(Number);
        if (cells.has(key(x + 1, y, z)) && cells.has(key(x - 1, y, z)) && cells.has(key(x, y + 1, z)) && cells.has(key(x, y - 1, z)) && cells.has(key(x, y, z + 1)) && cells.has(key(x, y, z - 1))) continue;
        seen.push([x, y, z, colour, 1, 1]);
    }
    const fill = (list, material) => {
        const mesh = new InstancedMesh(box, material, list.length);
        const m = new Matrix4();
        const colour = new Color();
        list.forEach(([x, y, z, c, size = 1, tall = 1], i) => {
            m.makeScale(size, size * tall, size);
            m.setPosition(x, y, z);
            mesh.setMatrixAt(i, m);
            mesh.setColorAt(i, colour.setHex(c));
        });
        mesh.instanceMatrix.needsUpdate = true;
        if (mesh.instanceColor) mesh.instanceColor.needsUpdate = true;
        island.add(mesh);
        return mesh;
    };
    fill(seen.concat(small), new MeshLambertMaterial());
    fill(glow, new MeshBasicMaterial());

    const lampA = new PointLight(0xffb45a, 26, 9, 1.6);
    lampA.position.set(hx + 1, hy + 2.2, hz + 3);
    const lampB = new PointLight(0xffc878, 18, 8, 1.6);
    lampB.position.set(hx - 1, hy + 2.4, hz + 5);
    const hearth = new PointLight(0xffd27a, 14, 6, 1.6);
    hearth.position.set(hx + 2.4, hy + 2, hz);
    island.add(lampA, lampB, hearth);

    // ---- flat pixel clouds that drift across the whole sky, behind the island and the headline
    camera.updateMatrixWorld();
    const right = new Vector3().setFromMatrixColumn(camera.matrixWorld, 0);
    const up = new Vector3().setFromMatrixColumn(camera.matrixWorld, 1);
    const back = new Vector3().setFromMatrixColumn(camera.matrixWorld, 2);
    const cloudMaterial = new MeshBasicMaterial({ color: 0x8a6cc9, transparent: true, opacity: 0.36, depthWrite: false });
    const SHAPES = [                    // rows of blocks: [x, y, wide]
        [[0, 0, 7], [1, 1, 4], [2, -1, 4]],
        [[0, 0, 5], [1, 1, 2]],
        [[0, 0, 9], [2, 1, 5], [1, -1, 6], [4, 2, 2]],
    ];
    const clouds = [];                  // across: 0 left .. 1 right, high: 0 top .. 1 bottom
    for (const [across, high, drift, shape, size] of [[0.02, 0.1, 0.5, 0, 1.3], [0.5, 0.05, 0.34, 1, 1.2], [0.78, 0.17, 0.6, 2, 1.0], [0.3, 0.03, 0.42, 1, 0.9]]) {
        const cloud = new Group();
        for (const [x, y, wide] of SHAPES[shape]) {
            const block = new Mesh(box, cloudMaterial);
            block.scale.set(wide * size, size, 0.1);
            block.position.set((x + wide / 2) * size, y * size, 0);
            cloud.add(block);
        }
        cloud.quaternion.copy(camera.quaternion);
        scene.add(cloud);
        clouds.push({ cloud, across, high, drift, s: null });
    }
    const placeClouds = () => {
        for (const c of clouds) {
            if (c.s === null) c.s = camera.left + c.across * (camera.right - camera.left);
            const h = camera.top - c.high * (camera.top - camera.bottom);
            c.cloud.position.copy(right).multiplyScalar(c.s).addScaledVector(up, h).addScaledVector(back, -40);
        }
    };

    // ---- size: drawn small, shown big and blocky
    const still = window.matchMedia('(prefers-reduced-motion: reduce)').matches;
    let width = 0, height = 0;
    const fit = () => {
        const outer = host.getBoundingClientRect();
        const at = (spot || host).getBoundingClientRect();
        width = outer.width;
        height = outer.height;
        if (!width || !height || !at.width || !at.height) return;
        const pixel = width < 700 ? 2 : 3;
        renderer.setPixelRatio(1);
        renderer.setSize(Math.ceil(width / pixel), Math.ceil(height / pixel), false);
        // the middle of the island lands on the middle of its box
        const unit = (2 * VIEW) / Math.min(at.width, at.height);
        const cx = at.left - outer.left + at.width / 2;
        const cy = at.top - outer.top + at.height / 2;
        camera.left = -cx * unit;
        camera.right = (width - cx) * unit;
        camera.top = cy * unit;
        camera.bottom = -(height - cy) * unit;
        camera.updateProjectionMatrix();
        placeClouds();
        draw();
    };

    // ---- turning: slowly by itself, or by dragging
    let angle = 2.2, speed = 0, dragging = false, lastX = 0, time = 0;
    const draw = () => {
        island.rotation.y = angle;
        island.position.y = Math.sin(time * 0.8) * 0.28 - 0.3;
        lampA.intensity = 26 + Math.sin(time * 9) * 2.5;
        renderer.render(scene, camera);
    };
    const onIsland = (e) => {
        const r = (spot || host).getBoundingClientRect();
        return e.clientX >= r.left && e.clientX <= r.right && e.clientY >= r.top && e.clientY <= r.bottom;
    };
    canvas.addEventListener('pointerdown', (e) => {
        if (!onIsland(e)) return;
        dragging = true;
        lastX = e.clientX;
        canvas.setPointerCapture(e.pointerId);
        host.classList.add('held');
    });
    canvas.addEventListener('pointermove', (e) => {
        if (!dragging) { host.classList.toggle('near', onIsland(e)); return; }
        speed = (e.clientX - lastX) * 0.012;
        angle += speed;
        lastX = e.clientX;
        if (still) draw();
    });
    const let_go = () => { dragging = false; host.classList.remove('held'); };
    canvas.addEventListener('pointerup', let_go);
    canvas.addEventListener('pointercancel', let_go);

    let visible = true, last = 0;
    new IntersectionObserver((entries) => { visible = entries[0].isIntersecting; }).observe(host);
    const frame = (now) => {
        requestAnimationFrame(frame);
        if (!visible || document.hidden || now - last < 33) return;
        const step = Math.min(0.1, (now - last) / 1000);
        last = now;
        if (still) return;
        time += step;
        if (!dragging) {
            angle += speed;
            speed *= 0.93;
            angle += 0.11 * step;
        }
        for (const c of clouds) {
            c.s += c.drift * step;
            if (c.s > camera.right + 2) c.s = camera.left - 18;
        }
        placeClouds();
        draw();
    };
    const watch = new ResizeObserver(fit);
    watch.observe(host);
    if (spot) watch.observe(spot);
    fit();
    host.classList.add('ready');
    requestAnimationFrame(frame);
}

if (host) {
    try {
        start();
    } catch (error) {
        host.classList.add('no3d');      // the page still works; the sky stays, the island is left out
    }
}

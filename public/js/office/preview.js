// /settings/avatar: a rotating 3D preview of my avatar, built with the office's own Dev and look
// model (dev.js), next to the controls. The page's inline script keeps window.__avatarLook current
// and fires `avatar:change`; without WebGL the 2D SVG preview stays.
import { THREE, renderer, scene, camera, P, hemi } from './scene.js';
import { Dev, lookFromAvatar } from './dev.js';

const holder = document.getElementById('preview3d'), flat = document.getElementById('preview');
if (renderer && holder && window.__avatarLook) {
  const W = 200, H = 260;
  renderer.setPixelRatio(Math.min(devicePixelRatio, 2));
  renderer.setSize(W, H);
  renderer.domElement.setAttribute('aria-hidden', 'true');
  holder.append(renderer.domElement);
  scene.background = new THREE.Color(P.bg);
  const key = new THREE.DirectionalLight('#fff6e8', P.sun); key.position.set(2, 4, 5);
  scene.add(hemi, key);
  const floor = new THREE.Mesh(new THREE.CircleGeometry(0.8, 40), new THREE.MeshStandardMaterial({ color: '#19a09b', transparent: true, opacity: 0.35 }));
  floor.rotation.x = -Math.PI / 2; scene.add(floor);

  const turn = new THREE.Group(); scene.add(turn);
  const dev = new Dev('preview', lookFromAvatar(window.__avatarLook), { tagless: true });
  turn.add(dev.root);
  dev.update('busy', false, { x: 0, z: 0, pose: 'stand', rot: 0 }, true);
  document.addEventListener('avatar:change', (e) => dev.rebuild(lookFromAvatar(e.detail)));

  camera.aspect = W / H; camera.fov = 30; camera.updateProjectionMatrix();
  camera.position.set(0, 1.6, 5.2); camera.lookAt(0, 1.05, 0);
  holder.hidden = false; flat.hidden = true;   // WebGL works: the 3D preview replaces the SVG
  const clock = new THREE.Clock();
  renderer.setAnimationLoop(() => {
    const dt = Math.min(clock.getDelta(), 0.1);
    turn.rotation.y += dt * 0.6;
    dev.tick(dt, clock.elapsedTime, null);
    renderer.render(scene, camera);
  });
}

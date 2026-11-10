// Makes Capacitor plugins whose Android build files predate AGP 9 build with the project's AGP 9.
// Runs before `cap sync android` (npm run mobile:sync); idempotent. Remove a patch once the plugin ships a fix.
import { existsSync, readFileSync, writeFileSync } from 'node:fs';
import { dirname, join } from 'node:path';
import { fileURLToPath } from 'node:url';

const root = join(dirname(fileURLToPath(import.meta.url)), '..');

const patches = [
  {
    // @capacitor-community/background-geolocation 1.3.1 (written for AGP 8.0).
    file: 'node_modules/@capacitor-community/background-geolocation/android/build.gradle',
    replace: [
      // AGP 9 rejects the non-optimizing default ProGuard file (minify is off anyway).
      ["getDefaultProguardFile('proguard-android.txt')", "getDefaultProguardFile('proguard-android-optimize.txt')"],
    ],
  },
];

for (const { file, replace } of patches) {
  const path = join(root, file);
  if (!existsSync(path)) continue;
  const before = readFileSync(path, 'utf8');
  let after = before;
  for (const [from, to] of replace) after = after.split(from).join(to);
  if (after !== before) {
    writeFileSync(path, after);
    console.log(`patched ${file}`);
  }
}

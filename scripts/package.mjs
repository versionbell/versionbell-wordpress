// Makes versionbell-reporter.zip, which WordPress installs, and says its SHA-256:
//   node scripts/package.mjs
// The same files give the same bytes on every computer: this is also the zip that versionbell.com gives.
import { createHash } from "node:crypto";
import { writeFileSync } from "node:fs";
import { fileURLToPath } from "node:url";
import { zipFolder } from "./zip.mjs";

const NAME = "versionbell-reporter.zip";
const data = zipFolder(fileURLToPath(new URL("../versionbell-reporter", import.meta.url)), "versionbell-reporter");
writeFileSync(NAME, data);
console.log(`${createHash("sha256").update(data).digest("hex")}  ${NAME}`);

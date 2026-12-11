#!/usr/bin/env node
/**
 * Menambahkan proyek dari src/data/projects.json yang belum ada di database,
 * tanpa menyentuh tabel lain. Proyek yang slug-nya sudah ada dibiarkan apa
 * adanya, sehingga perubahan lewat CMS tidak tertimpa.
 *
 * Jalankan: node scripts/seed-projects.mjs
 */
import { readFileSync } from 'node:fs';
import { dirname, join } from 'node:path';
import { fileURLToPath } from 'node:url';
import pg from 'pg';
import { loadEnv } from './env.mjs';

loadEnv();

const root = join(dirname(fileURLToPath(import.meta.url)), '..');
const projects = JSON.parse(readFileSync(join(root, 'src', 'data', 'projects.json'), 'utf8'));

if (!process.env.DATABASE_URL) {
  console.error('DATABASE_URL belum diatur.');
  process.exit(1);
}

const client = new pg.Client({
  connectionString: process.env.DATABASE_URL,
  ssl: process.env.DATABASE_SSL === 'true' ? { rejectUnauthorized: false } : undefined,
});

await client.connect();
let added = 0;
try {
  for (const p of projects) {
    const res = await client.query(
      `INSERT INTO projects
        (slug, title, summary, description, features, tech, gallery, cover_image, client,
         category, year, repo_name, repo_url, demo_url, is_private, source, featured, sort_order)
       VALUES ($1,$2,$3,$4,$5,$6,$7,$8,$9,$10,$11,$12,$13,$14,$15,$16,$17,$18)
       ON CONFLICT (slug) DO NOTHING`,
      [
        p.slug, p.title, p.summary, p.description, p.features ?? [], p.tech ?? [], p.gallery ?? [],
        p.cover_image ?? null, p.client ?? null, p.category ?? 'Aplikasi', p.year ?? null,
        p.repo_name ?? null, p.repo_url ?? null, p.demo_url ?? null, p.is_private ?? false,
        p.source ?? 'manual', p.featured ?? false, p.sort_order ?? 0,
      ],
    );
    if (res.rowCount) {
      added += 1;
      console.log(`+ ${p.slug}`);
    }
  }
  console.log(`${added} proyek baru ditambahkan (${projects.length} di berkas).`);
} finally {
  await client.end();
}

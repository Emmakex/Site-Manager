import { createHash } from 'node:crypto';
import { fromJsonSchema } from '@modelcontextprotocol/server';

export const EDITORIAL_SCOPE = 'editorial.daily.write';
export type EditorialAcceptanceInput = {
  manifest: {
    run_id: string; language: string; title: string; slug: string;
    content: string; excerpt: string; alt: string;
    image: { filename: string; mime: 'image/webp'; sha256: string; bytes: number; width: number; height: number };
  };
  image_base64: string;
};

const stringField = (maxLength: number) => ({ type: 'string' as const, minLength: 1, maxLength });
export const editorialAcceptanceSchema = fromJsonSchema<EditorialAcceptanceInput>({
  type: 'object', additionalProperties: false, required: ['manifest', 'image_base64'],
  properties: {
    manifest: {
      type: 'object', additionalProperties: false,
      required: ['run_id','language','title','slug','content','excerpt','alt','image'],
      properties: {
        run_id: { ...stringField(80), pattern: '^[a-z0-9][a-z0-9_-]{7,79}$' },
        language: { ...stringField(5), pattern: '^[a-z]{2}(?:_[A-Z]{2})?$' },
        title: stringField(512), slug: { ...stringField(160), pattern: '^[a-z0-9]+(?:-[a-z0-9]+)*$' },
        content: stringField(100000), excerpt: stringField(4000), alt: stringField(800),
        image: {
          type: 'object', additionalProperties: false, required: ['filename','mime','sha256','bytes','width','height'],
          properties: {
            filename: { ...stringField(120), pattern: '^[a-zA-Z0-9_-]+[.]webp$' },
            mime: { const: 'image/webp' }, sha256: { type: 'string', pattern: '^[a-f0-9]{64}$' },
            bytes: { type: 'integer', minimum: 1, maximum: 200000 },
            width: { type: 'integer', minimum: 1, maximum: 1536 },
            height: { type: 'integer', minimum: 1, maximum: 1536 },
          },
        },
      },
    },
    image_base64: { ...stringField(266668), pattern: '^[A-Za-z0-9+/]+={0,2}$' },
  },
});

function record(x: unknown): x is Record<string, unknown> {
  return typeof x === 'object' && x !== null && !Array.isArray(x);
}
function exact(x: unknown, keys: string[]): x is Record<string, unknown> {
  return record(x) && Object.keys(x).length === keys.length && keys.every(k => Object.hasOwn(x,k));
}
function text(x: unknown, max: number, pattern?: RegExp): x is string {
  return typeof x === 'string' && x.trim() !== '' && Buffer.byteLength(x,'utf8') <= max && (!pattern || pattern.test(x));
}
function integer(x: unknown, max: number): x is number {
  return typeof x === 'number' && Number.isSafeInteger(x) && x >= 1 && x <= max;
}
export function acceptanceSite(restBase: URL): string | null {
  // Acceptance never addresses a customer origin. Local fixture via forwarded port only.
  if (restBase.protocol !== 'http:' || !['localhost','127.0.0.1'].includes(restBase.hostname)
      || restBase.pathname !== '/wp-json/site-manager/v1/' || restBase.username || restBase.password
      || restBase.search || restBase.hash) return null;
  return restBase.origin + '/';
}
export function validateEditorialAcceptance(input: unknown): input is EditorialAcceptanceInput {
  if (!exact(input,['manifest','image_base64'])) return false;
  const m=input.manifest;
  if (!exact(m,['run_id','language','title','slug','content','excerpt','alt','image'])
      || !text(m.run_id,80,/^[a-z0-9][a-z0-9_-]{7,79}$/)
      || !text(m.language,5,/^[a-z]{2}(?:_[A-Z]{2})?$/)
      || !text(m.title,512) || !text(m.slug,160,/^[a-z0-9]+(?:-[a-z0-9]+)*$/)
      || !text(m.content,100000) || !text(m.excerpt,4000) || !text(m.alt,800)) return false;
  const i=m.image;
  if (!exact(i,['filename','mime','sha256','bytes','width','height'])
      || !text(i.filename,120,/^[a-zA-Z0-9_-]+[.]webp$/) || i.mime !== 'image/webp'
      || !text(i.sha256,64,/^[a-f0-9]{64}$/) || !integer(i.bytes,200000)
      || !integer(i.width,1536) || !integer(i.height,1536)
      || !text(input.image_base64,266668,/^[A-Za-z0-9+/]+={0,2}$/)) return false;
  const bytes=Buffer.from(input.image_base64,'base64');
  return bytes.length===i.bytes && bytes.toString('base64')===input.image_base64
    && bytes.length>=12 && bytes.subarray(0,4).toString()==='RIFF' && bytes.subarray(8,12).toString()==='WEBP'
    && createHash('sha256').update(bytes).digest('hex')===i.sha256;
}

export function editorialReceipt(data: unknown, site: string, connection: string, generation: number): Record<string,unknown> | null {
  if (!record(data) || data.acceptance_only!==true || data.site_url!==site
      || data.connection_id!==connection || data.generation!==generation || data.native_published!==true
      || data.public_verified!==false || (data.status!=='published_public_verification_incomplete' && data.status!=='readback_only')
      || !integer(data.reservation_id,Number.MAX_SAFE_INTEGER) || !integer(data.post_id,Number.MAX_SAFE_INTEGER)
      || !integer(data.attachment_id,Number.MAX_SAFE_INTEGER) || data.post_id===data.attachment_id
      || JSON.stringify(data.completed_phases)!==JSON.stringify(['create_draft','upload_image','apply_alt','assign_featured','publish'])
      || data.phase!=='public_readback') return null;
  return { acceptance_only:true,site_url:site,connection_id:connection,generation,
    reservation_id:data.reservation_id,post_id:data.post_id,attachment_id:data.attachment_id,
    status:data.status,native_published:true,public_verified:false,
    completed_phases:['create_draft','upload_image','apply_alt','assign_featured','publish'],phase:'public_readback' };
}

import { acceptanceSite, validateEditorialAcceptance, editorialReceipt, EDITORIAL_SCOPE, type EditorialAcceptanceInput } from './editorial-acceptance.js';
import type { BridgeConfig } from './config.js';

export type SiteManagerReadResource =
  | 'connection'
  | 'discovery'
  | 'capabilities'
  | 'diagnostics'
  | 'content/targets'
  | 'content/page'
  | 'media/images'
  | 'theme/model'
  | 'theme/package/state'
  | 'acceptance/remote/job';

export type SiteManagerWriteResource =
  | 'write/theme/plan'
  | 'write/theme/apply'
  | 'write/theme/rollback'
  | 'write/theme/bootstrap/plan'
  | 'write/theme/bootstrap/apply'
  | 'write/theme/bootstrap/rollback'
  | 'write/theme/package/plan'
  | 'write/theme/package/apply'
  | 'write/theme/package/rollback'
  | 'write/content/plan'
  | 'write/content/apply'
  | 'write/content/rollback'
  | 'write/content/create/plan'
  | 'write/content/create/apply'
  | 'write/content/create/rollback'
  | 'write/content/featured-image/plan'
  | 'write/content/featured-image/apply'
  | 'write/content/featured-image/rollback'
  | 'write/content/image-alt/plan'
  | 'write/content/image-alt/apply'
  | 'write/content/image-alt/rollback'
  | 'write/content/image-upload/plan'
  | 'write/content/image-upload/apply'
  | 'write/navigation/plan'
  | 'write/navigation/apply'
  | 'write/navigation/rollback'
  | 'write/seo/plan'
  | 'write/seo/apply'
  | 'write/seo/rollback'
  | 'acceptance/remote/content-only/start'
  | 'acceptance/remote/navigation-only/start'
  | 'acceptance/remote/seo-only/start'
  | 'acceptance/remote/fixture/content'
  | 'acceptance/remote/fixture/navigation'
  | 'acceptance/remote/report'
  | 'acceptance/remote/cleanup'
  | 'acceptance/editorial/daily';

type JsonRecord = Record<string, unknown>;

function isRecord(value: unknown): value is JsonRecord {
  return typeof value === 'object' && value !== null && !Array.isArray(value);
}

export class SiteManagerClientError extends Error {
  public constructor(message: string) {
    super(message);
    this.name = 'SiteManagerClientError';
  }
}

export class SiteManagerClient {
  private readonly fetchImpl: typeof fetch;

  public constructor(
    private readonly config: Pick<BridgeConfig, 'restBase' | 'token' | 'connectionId' | 'timeoutMs' | 'editorialAcceptanceEnabled'>,
    fetchImpl: typeof fetch = fetch,
  ) {
    this.fetchImpl = fetchImpl;
  }

  public async editorialAcceptance(input: EditorialAcceptanceInput): Promise<JsonRecord> {
    const site=acceptanceSite(this.config.restBase);
    if (this.config.editorialAcceptanceEnabled!==true || site===null || !validateEditorialAcceptance(input)) {
      throw new SiteManagerClientError('Editorial acceptance disabled or invalid input.');
    }
    const identity=await this.connectionState();
    const generation=identity.generation;
    if (identity.enabled!==true || identity.connection_id!==this.config.connectionId
        || typeof generation!=='number' || !Number.isSafeInteger(generation) || generation<1
        || !Array.isArray(identity.scopes) || !identity.scopes.includes(EDITORIAL_SCOPE)) {
      throw new SiteManagerClientError('Editorial acceptance identity or scope denied.');
    }
    const data=await this.request('acceptance/editorial/daily','POST',{
      site_url:site,connection_id:this.config.connectionId,generation,manifest:input.manifest,image_base64:input.image_base64,
    });
    const receipt=editorialReceipt(data,site,this.config.connectionId,generation);
    if (receipt===null) throw new SiteManagerClientError('Editorial acceptance receipt uncertain; do not retry.');
    return receipt;
  }

  public async connectionState(): Promise<JsonRecord> {
    const data = await this.request('connection', 'GET');
    if (!isRecord(data)) {
      throw new SiteManagerClientError('Site Manager returned an invalid connection contract.');
    }
    return data;
  }

  public async grantedScopes(): Promise<string[]> {
    const state = await this.connectionState();
    const scopes = state.scopes;
    if (!Array.isArray(scopes)) return [];
    return scopes.filter((scope): scope is string => typeof scope === 'string');
  }

  public async siteRead(): Promise<JsonRecord> {
    const discovery = await this.request('discovery', 'GET');
    const capabilities = await this.request('capabilities', 'GET');
    return {
      connection_id: this.config.connectionId,
      discovery,
      capabilities,
    };
  }

  public async contentTargets(): Promise<JsonRecord> {
    const targets = await this.request('content/targets', 'GET');
    if (!isRecord(targets)) {
      throw new SiteManagerClientError('Site Manager returned invalid published content targets.');
    }
    return {
      ...targets,
      connection_id: this.config.connectionId,
    };
  }

  public async contentPage(input: { post_type: 'post' | 'page'; page: number }): Promise<JsonRecord> {
    if ((input.post_type !== 'post' && input.post_type !== 'page') ||
        !Number.isInteger(input.page) || input.page < 1 || input.page > 10000) {
      throw new SiteManagerClientError('Unsafe content page selector.');
    }
    const targets = await this.request('content/page', 'GET', undefined, input);
    if (!isRecord(targets)) {
      throw new SiteManagerClientError('Site Manager returned invalid paginated content targets.');
    }
    return { ...targets, connection_id: this.config.connectionId };
  }

  public async publicImages(input: {page: number}): Promise<JsonRecord> {
    if (!Number.isInteger(input.page) || input.page < 1 || input.page > 1000) {
      throw new SiteManagerClientError('Unsafe image page selector.');
    }
    const result = await this.request('media/images', 'GET', undefined, input);
    if (!isRecord(result)) throw new SiteManagerClientError('Invalid public image sample.');
    return { ...result, connection_id: this.config.connectionId };
  }

  public async themeModel(): Promise<JsonRecord> {
    const model = await this.request('theme/model', 'GET');
    if (!isRecord(model)) {
      throw new SiteManagerClientError('Site Manager returned invalid Theme model structure.');
    }
    return {
      ...model,
      connection_id: this.config.connectionId,
    };
  }

  public async themePackageState(): Promise<JsonRecord> {
    const state = await this.request('theme/package/state', 'GET');
    if (!isRecord(state)) {
      throw new SiteManagerClientError('Site Manager returned invalid Theme package readback.');
    }
    return { ...state, connection_id: this.config.connectionId };
  }

  public async diagnostics(): Promise<JsonRecord> {
    const diagnostics = await this.request('diagnostics', 'GET');
    return {
      connection_id: this.config.connectionId,
      diagnostics,
    };
  }

  public async themeBootstrapPlan(input: {
    fields: Record<string, string | { label: string; url: string }>;
    reason?: string;
  }): Promise<unknown> {
    return this.request('write/theme/bootstrap/plan', 'POST', input);
  }

  public async themeBootstrapApply(input: { plan_id: string; confirmed: boolean }): Promise<unknown> {
    return this.request('write/theme/bootstrap/apply', 'POST', input);
  }

  public async themeBootstrapRollback(input: { plan_id: string; confirmed: boolean }): Promise<unknown> {
    return this.request('write/theme/bootstrap/rollback', 'POST', input);
  }

  public async themePackagePlan(input: {
    theme_slug: string;
    package_sha256: string;
    package_base64: string;
    source_commit_sha: string;
    source_run_id: number;
    source_artifact_id: number;
    reason?: string;
  }): Promise<unknown> {
    return this.request('write/theme/package/plan', 'POST', input);
  }

  public async themePackageApply(input: { plan_id: string; confirmed: boolean }): Promise<unknown> {
    return this.request('write/theme/package/apply', 'POST', input);
  }

  public async themePackageRollback(input: { plan_id: string; confirmed: boolean }): Promise<unknown> {
    return this.request('write/theme/package/rollback', 'POST', input);
  }

  public async themeUpdatePlan(input: { fields: Record<string, string>; reason?: string }): Promise<unknown> {
    return this.request('write/theme/plan', 'POST', input);
  }

  public async themeUpdateApply(input: { plan_id: string; confirmed: boolean }): Promise<unknown> {
    return this.request('write/theme/apply', 'POST', input);
  }

  public async themeUpdateRollback(input: { plan_id: string; confirmed: boolean }): Promise<unknown> {
    return this.request('write/theme/rollback', 'POST', input);
  }

  public async imageUploadPlan(input: {parent_id: number; manifest: JsonRecord}): Promise<unknown> {
    return this.request('write/content/image-upload/plan','POST',input);
  }
  public async imageUploadApply(input: {plan_id: string; confirmed: boolean; image_base64: string}): Promise<unknown> {
    if (input.confirmed !== true || input.image_base64.length > 2666668) {
      throw new SiteManagerClientError('Unapproved or oversized image upload.');
    }
    return this.request('write/content/image-upload/apply','POST',input);
  }

  public async imageAltPlan(input: {attachment_id: number; parent_id: number; alt: string; reason?: string}): Promise<unknown> {
    return this.request('write/content/image-alt/plan', 'POST', input);
  }
  public async imageAltApply(input: {plan_id: string; confirmed: boolean}): Promise<unknown> {
    return this.request('write/content/image-alt/apply', 'POST', input);
  }
  public async imageAltRollback(input: {plan_id: string; confirmed: boolean}): Promise<unknown> {
    return this.request('write/content/image-alt/rollback', 'POST', input);
  }

  public async featuredImagePlan(input: {post_id: number; attachment_id: number; reason?: string}): Promise<unknown> {
    return this.request('write/content/featured-image/plan', 'POST', input);
  }
  public async featuredImageApply(input: {plan_id: string; confirmed: boolean}): Promise<unknown> {
    return this.request('write/content/featured-image/apply', 'POST', input);
  }
  public async featuredImageRollback(input: {plan_id: string; confirmed: boolean}): Promise<unknown> {
    return this.request('write/content/featured-image/rollback', 'POST', input);
  }

  public async contentCreatePlan(input: { post_type: 'post' | 'page'; fields: JsonRecord; reason?: string }): Promise<unknown> {
    return this.request('write/content/create/plan', 'POST', input);
  }

  public async contentCreateApply(input: { plan_id: string; confirmed: boolean }): Promise<unknown> {
    return this.request('write/content/create/apply', 'POST', input);
  }

  public async contentCreateRollback(input: { plan_id: string; confirmed: boolean }): Promise<unknown> {
    return this.request('write/content/create/rollback', 'POST', input);
  }

  public async contentUpdatePlan(input: { post_id: number; fields: JsonRecord; reason?: string }): Promise<unknown> {
    return this.request('write/content/plan', 'POST', input);
  }

  public async contentUpdateApply(input: { plan_id: string; confirmed: boolean }): Promise<unknown> {
    return this.request('write/content/apply', 'POST', input);
  }

  public async contentUpdateRollback(input: { plan_id: string; confirmed: boolean }): Promise<unknown> {
    return this.request('write/content/rollback', 'POST', input);
  }

  public async navigationUpdatePlan(input: { provider: string; target_id: number; fields: JsonRecord; reason?: string }): Promise<unknown> {
    return this.request('write/navigation/plan', 'POST', input);
  }

  public async navigationUpdateApply(input: { plan_id: string; confirmed: boolean }): Promise<unknown> {
    return this.request('write/navigation/apply', 'POST', input);
  }

  public async navigationUpdateRollback(input: { plan_id: string; confirmed: boolean }): Promise<unknown> {
    return this.request('write/navigation/rollback', 'POST', input);
  }

  public async seoUpdatePlan(input: { post_id: number; fields: JsonRecord; reason?: string }): Promise<unknown> {
    return this.request('write/seo/plan', 'POST', input);
  }

  public async seoUpdateApply(input: { plan_id: string; confirmed: boolean }): Promise<unknown> {
    return this.request('write/seo/apply', 'POST', input);
  }

  public async seoUpdateRollback(input: { plan_id: string; confirmed: boolean }): Promise<unknown> {
    return this.request('write/seo/rollback', 'POST', input);
  }

  public async remoteAcceptanceStartContentOnly(): Promise<JsonRecord> {
    const data = await this.request('acceptance/remote/content-only/start', 'POST', {});
    if (!isRecord(data)) {
      throw new SiteManagerClientError('Site Manager returned an invalid content-only acceptance start contract.');
    }
    return data;
  }

  public async remoteAcceptanceStartNavigationOnly(): Promise<JsonRecord> {
    const data = await this.request('acceptance/remote/navigation-only/start', 'POST', {});
    if (!isRecord(data)) {
      throw new SiteManagerClientError('Site Manager returned an invalid navigation-only acceptance start contract.');
    }
    return data;
  }

  public async remoteAcceptanceStartSeoOnly(): Promise<JsonRecord> {
    const data = await this.request('acceptance/remote/seo-only/start', 'POST', {});
    if (!isRecord(data)) {
      throw new SiteManagerClientError('Site Manager returned an invalid SEO-only acceptance start contract.');
    }
    return data;
  }

  public async remoteAcceptanceJob(): Promise<JsonRecord> {
    const data = await this.request('acceptance/remote/job', 'GET');
    if (!isRecord(data)) {
      throw new SiteManagerClientError('Site Manager returned an invalid remote acceptance job contract.');
    }
    return data;
  }

  public async remoteAcceptanceCreateContentFixture(runId: string): Promise<JsonRecord> {
    return this.remoteAcceptanceMutation('acceptance/remote/fixture/content', { run_id: runId });
  }

  public async remoteAcceptanceCreateNavigationFixture(runId: string): Promise<JsonRecord> {
    return this.remoteAcceptanceMutation('acceptance/remote/fixture/navigation', { run_id: runId });
  }

  public async remoteAcceptanceReport(input: {
    run_id: string;
    step: string;
    success: boolean;
    evidence?: JsonRecord;
  }): Promise<JsonRecord> {
    return this.remoteAcceptanceMutation('acceptance/remote/report', input);
  }

  public async remoteAcceptanceCleanup(runId: string): Promise<JsonRecord> {
    return this.remoteAcceptanceMutation('acceptance/remote/cleanup', { run_id: runId });
  }

  private async remoteAcceptanceMutation(resource: Extract<SiteManagerWriteResource, `acceptance/${string}`>, body: unknown): Promise<JsonRecord> {
    const data = await this.request(resource, 'POST', body);
    if (!isRecord(data)) {
      throw new SiteManagerClientError('Site Manager returned an invalid remote acceptance mutation contract.');
    }
    return data;
  }

  private async request(resource: SiteManagerReadResource | SiteManagerWriteResource, method: 'GET' | 'POST', body?: unknown, query?: { post_type?: 'post' | 'page'; page: number }): Promise<unknown> {
    const endpoint = new URL(resource, this.config.restBase);
    if (query) {
      if (query.post_type !== undefined) endpoint.searchParams.set('post_type', query.post_type);
      endpoint.searchParams.set('page', String(query.page));
    }
    if (endpoint.origin !== this.config.restBase.origin) {
      throw new SiteManagerClientError('Site Manager target origin changed unexpectedly.');
    }

    const headers: Record<string, string> = {
      accept: 'application/json',
      authorization: `Bearer ${this.config.token}`,
      'user-agent': 'site-manager-mcp/0.5.0',
    };
    // Native image decoding, re-encoding and thumbnail creation may outlive ordinary reads.
    const timeout = (resource === 'write/content/image-upload/apply' || resource === 'acceptance/editorial/daily') ? 60000 : this.config.timeoutMs;
    const init: RequestInit = {
      method,
      headers,
      redirect: 'error',
      signal: AbortSignal.timeout(timeout),
    };
    if (method === 'POST') {
      headers['content-type'] = 'application/json';
      init.body = JSON.stringify(body ?? {});
    }

    let response: Response;
    try {
      response = await this.fetchImpl(endpoint, init);
    } catch (error) {
      if (resource === 'write/content/image-upload/apply' && error instanceof Error && error.name === 'TimeoutError') {
        throw new SiteManagerClientError('image_upstream_timeout');
      }
      throw new SiteManagerClientError('Site Manager request failed before a valid response was received.');
    }

    if (!response.ok) {
      throw new SiteManagerClientError(`Site Manager request failed with HTTP ${response.status}.`);
    }

    let payload: unknown;
    try {
      payload = await response.json();
    } catch {
      throw new SiteManagerClientError('Site Manager returned invalid JSON.');
    }

    if (!isRecord(payload) || !Object.prototype.hasOwnProperty.call(payload, 'data')) {
      throw new SiteManagerClientError('Site Manager returned an unexpected response contract.');
    }

    return payload.data;
  }
}

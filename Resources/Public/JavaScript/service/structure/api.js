import { isObject, isStringMap } from "../../lib/guards.js";
import {
  recordKey
} from "../../lib/structure/enrichment.js";
import { StructureAnalysisError } from "../../lib/structure/error.js";
import { postJson } from "../backend-api.js";
import { RequestError } from "../request-error.js";
const MAX_RECORDS_PER_REQUEST = 200;
class StructureAnalysisApi {
  async issueTicket(pageId, languageId, options) {
    const { signal } = options;
    const value = await this.post("mindfula11y_structure_ticket_issue", "ticket", { pageId, languageId }, signal);
    if (!this.isTicket(value)) {
      throw new StructureAnalysisError("ticket", "The backend returned an invalid structure analysis ticket.");
    }
    return value;
  }
  async fetchRecordMetadata(requests, options) {
    const { signal } = options;
    const metadata = /* @__PURE__ */ new Map();
    for (let offset = 0; offset < requests.length; offset += MAX_RECORDS_PER_REQUEST) {
      signal.throwIfAborted();
      const value = await this.post(
        "mindfula11y_structure_enrich",
        "enrich",
        { records: requests.slice(offset, offset + MAX_RECORDS_PER_REQUEST) },
        signal
      );
      if (!this.isMetadataResponse(value)) {
        throw new StructureAnalysisError("enrich", "The backend returned invalid structure editing metadata.");
      }
      for (const record of value.records) {
        metadata.set(recordKey(record), record);
      }
    }
    signal.throwIfAborted();
    return metadata;
  }
  /**
   * Posts to a registered AJAX route via the shared transport. A refusal the
   * backend explains (a RequestError with its localized reason) and an abort
   * pass through; every other failure — an unregistered route, a network
   * error, an unreadable response — is restated as this flow's typed failure
   * code, which the structure views can localize.
   */
  async post(endpointKey, code, body, signal) {
    try {
      return await postJson(endpointKey, body, { signal });
    } catch (error) {
      if (error instanceof RequestError || signal.aborted) {
        throw error;
      }
      throw new StructureAnalysisError(code, `The request to the backend AJAX route "${endpointKey}" failed.`);
    }
  }
  isTicket(value) {
    if (!isObject(value)) {
      return false;
    }
    return typeof value.url === "string" && /^https?:\/\//.test(value.url) && typeof value.requestId === "string" && /^[a-f0-9]{32}$/.test(value.requestId);
  }
  isMetadataResponse(value) {
    if (!isObject(value) || !Array.isArray(value.records)) {
      return false;
    }
    return value.records.length <= MAX_RECORDS_PER_REQUEST && value.records.every((record) => this.isMetadata(record));
  }
  isMetadata(value) {
    if (!isObject(value)) {
      return false;
    }
    return typeof value.tableName === "string" && typeof value.columnName === "string" && typeof value.uid === "number" && Number.isInteger(value.uid) && typeof value.editLink === "string" && typeof value.label === "string" && isStringMap(value.availableValues);
  }
}
export {
  StructureAnalysisApi
};

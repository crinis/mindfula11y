import { createErrorCollector, groupBy } from "./analysis.js";
import { extractRecord, indexStructureNodes } from "./annotations.js";
import {
  explicitRole,
  resolveExposure,
  resolveNameFromAttributes,
  resolveNameFromContent
} from "./element-exposure.js";
const ERROR_KEYS = {
  missingMain: "mindfula11y.structure.landmarks.error.missingMain",
  duplicateMain: "mindfula11y.structure.landmarks.error.duplicateMain",
  duplicateBanner: "mindfula11y.structure.landmarks.error.duplicateBanner",
  duplicateContentinfo: "mindfula11y.structure.landmarks.error.duplicateContentinfo",
  duplicateSameLabel: "mindfula11y.structure.landmarks.error.duplicateSameLabel",
  multipleUnlabeled: "mindfula11y.structure.landmarks.error.multipleUnlabeledLandmarks",
  mainNotTopLevel: "mindfula11y.structure.landmarks.error.mainNotTopLevel",
  bannerNotTopLevel: "mindfula11y.structure.landmarks.error.bannerNotTopLevel",
  contentinfoNotTopLevel: "mindfula11y.structure.landmarks.error.contentinfoNotTopLevel",
  roleWithoutName: "mindfula11y.structure.landmarks.error.roleWithoutName"
};
const SINGLETON_TOP_LEVEL_ROLES = {
  main: { duplicate: ERROR_KEYS.duplicateMain, notTopLevel: ERROR_KEYS.mainNotTopLevel },
  banner: { duplicate: ERROR_KEYS.duplicateBanner, notTopLevel: ERROR_KEYS.bannerNotTopLevel },
  contentinfo: { duplicate: ERROR_KEYS.duplicateContentinfo, notTopLevel: ERROR_KEYS.contentinfoNotTopLevel }
};
const LANDMARK_ROLES = /* @__PURE__ */ new Set([
  "banner",
  "main",
  "navigation",
  "complementary",
  "contentinfo",
  "region",
  "search",
  "form"
]);
const NATIVE_LANDMARK_SELECTOR = "main, nav, aside, search, form, section, header, footer";
const LANDMARK_SELECTOR = `[role], ${NATIVE_LANDMARK_SELECTOR}`;
const SECTIONING_SCOPE = "article:not([role]), aside:not([role]), nav:not([role]), section:not([role]), [role=article], [role=complementary], [role=navigation], [role=region]";
const SECTIONING_OR_MAIN_SCOPE = `${SECTIONING_SCOPE}, main:not([role]), [role=main]`;
const isNestedIn = (element, scope) => (element.parentElement?.closest(scope) ?? null) !== null;
const nativeRole = (element, label) => {
  switch (element.tagName.toLowerCase()) {
    case "main":
      return "main";
    case "nav":
      return "navigation";
    case "search":
      return "search";
    case "form":
      return label !== "" ? "form" : "";
    case "section":
      return label !== "" ? "region" : "";
    case "aside":
      return label !== "" || !isNestedIn(element, SECTIONING_SCOPE) ? "complementary" : "";
    case "header":
      return isNestedIn(element, SECTIONING_OR_MAIN_SCOPE) ? "" : "banner";
    case "footer":
      return isNestedIn(element, SECTIONING_OR_MAIN_SCOPE) ? "" : "contentinfo";
    default:
      return "";
  }
};
const resolveRole = (element, label) => {
  const role = explicitRole(element);
  return role !== "" && role !== "none" && role !== "presentation" ? role : nativeRole(element, label);
};
const navigationSignature = (element, doc, isExposed) => {
  const links = Array.from(element.querySelectorAll("a[href]")).filter(isExposed).map((link) => `${resolveNameFromContent(link, doc)}\0${link.href}`).sort();
  return links.length === 0 ? "" : JSON.stringify(links);
};
const analyzeLandmarks = (doc, options = {}) => {
  const viewport = options.viewport ?? "desktop";
  const isExposed = resolveExposure(options.isExposed);
  const labels = /* @__PURE__ */ new Map();
  const labelOf = (element) => {
    let label = labels.get(element);
    if (label === void 0) {
      label = resolveNameFromAttributes(element, doc);
      labels.set(element, label);
    }
    return label;
  };
  const candidates = Array.from(doc.querySelectorAll(LANDMARK_SELECTOR)).filter((element) => {
    const role = explicitRole(element);
    return role === "" || role === "none" || role === "presentation" ? element.matches(NATIVE_LANDMARK_SELECTOR) : LANDMARK_ROLES.has(role);
  });
  const index = indexStructureNodes(candidates);
  const roles = /* @__PURE__ */ new Map();
  const withoutEffect = /* @__PURE__ */ new Set();
  const elements = candidates.filter((element) => {
    if (!isExposed(element)) {
      return false;
    }
    let role = resolveRole(element, labelOf(element));
    if (!LANDMARK_ROLES.has(role)) {
      role = extractRecord(element)?.storedValue ?? "";
      if (!LANDMARK_ROLES.has(role)) {
        return false;
      }
      withoutEffect.add(element);
    }
    roles.set(element, role);
    return true;
  });
  const nodesByElement = /* @__PURE__ */ new Map();
  const elementByNode = /* @__PURE__ */ new Map();
  const flat = [];
  elements.forEach((element) => {
    const label = labelOf(element);
    const record = extractRecord(element);
    const node = {
      id: index.get(element)?.id ?? "",
      documentOrder: index.get(element)?.documentOrder ?? 0,
      role: roles.get(element) ?? "",
      label,
      availableRoles: {},
      record,
      viewports: [viewport],
      errors: [],
      children: []
    };
    nodesByElement.set(element, node);
    elementByNode.set(node, element);
    if (!withoutEffect.has(element)) {
      flat.push(node);
    }
  });
  const rootNodes = [];
  const nested = /* @__PURE__ */ new Set();
  elements.forEach((element) => {
    const node = nodesByElement.get(element);
    if (node === void 0) {
      return;
    }
    let ancestor = element.parentElement;
    while (ancestor !== null && (!nodesByElement.has(ancestor) || withoutEffect.has(ancestor))) {
      ancestor = ancestor.parentElement;
    }
    const parent = ancestor === null ? void 0 : nodesByElement.get(ancestor);
    if (parent === void 0) {
      rootNodes.push(node);
    } else {
      parent.children.push(node);
      nested.add(node);
    }
  });
  const collector = createErrorCollector(viewport);
  if (!flat.some((node) => node.role === "main")) {
    collector.pageError(ERROR_KEYS.missingMain, "moderate");
  }
  for (const element of withoutEffect) {
    const node = nodesByElement.get(element);
    if (node !== void 0) {
      collector.nodeError(node, ERROR_KEYS.roleWithoutName, "minor");
    }
  }
  if (flat.length > 0) {
    for (const [role, keys] of Object.entries(SINGLETON_TOP_LEVEL_ROLES)) {
      const instances = flat.filter((node) => node.role === role);
      if (instances.length > 1) {
        for (const node of instances) {
          collector.nodeError(node, keys.duplicate, "moderate");
        }
      }
      for (const node of instances) {
        if (nested.has(node)) {
          collector.nodeError(node, keys.notTopLevel, "moderate");
        }
      }
    }
    const isSingletonRole = (role) => role in SINGLETON_TOP_LEVEL_ROLES;
    const byRoleAndLabel = groupBy(
      flat,
      (node) => node.label === "" || isSingletonRole(node.role) ? null : `${node.role}\0${node.label}`
    );
    for (const group of byRoleAndLabel.values()) {
      if (group.length < 2) {
        continue;
      }
      const signatures = group.every((node) => node.role === "navigation") ? group.map((node) => {
        const element = elementByNode.get(node);
        return element === void 0 ? "" : navigationSignature(element, doc, isExposed);
      }) : [];
      const identicalNavigation = signatures[0] !== void 0 && signatures[0] !== "" && new Set(signatures).size === 1;
      if (!identicalNavigation) {
        for (const node of group) {
          collector.nodeError(node, ERROR_KEYS.duplicateSameLabel, "moderate");
        }
      }
    }
    const unlabeledByRole = groupBy(
      flat,
      (node) => node.label !== "" || node.role === "" || isSingletonRole(node.role) ? null : node.role
    );
    for (const group of unlabeledByRole.values()) {
      if (group.length < 2) {
        continue;
      }
      for (const node of group) {
        collector.nodeError(node, ERROR_KEYS.multipleUnlabeled, "moderate");
      }
    }
  }
  return { nodes: rootNodes, errors: collector.errors };
};
export {
  analyzeLandmarks
};

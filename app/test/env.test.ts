import { describe, expect, it } from "vitest";
import { isOpenCollectiveStaging, providerUrls } from "../src/env";
import { openCollectiveAdapter } from "../src/providers/open-collective";

describe("Open Collective staging mode", () => {
  it("defaults to production", () => {
    expect(providerUrls({})).toMatchObject({ ocBase: "https://opencollective.com", ocApi: "https://api.opencollective.com" });
    expect(isOpenCollectiveStaging({ OPENCOLLECTIVE_STAGING: "false" })).toBe(false);
    expect(isOpenCollectiveStaging({ OPENCOLLECTIVE_STAGING: "" })).toBe(false);
  });

  it("OPENCOLLECTIVE_STAGING switches to staging.opencollective.com and its API", () => {
    for (const v of ["true", "1", " TRUE "]) {
      expect(providerUrls({ OPENCOLLECTIVE_STAGING: v })).toMatchObject({
        ocBase: "https://staging.opencollective.com",
        ocApi: "https://api-staging.opencollective.com",
        githubOAuth: "https://github.com",
      });
    }
  });

  it("explicit base URLs still win over staging", () => {
    expect(providerUrls({ OPENCOLLECTIVE_STAGING: "true", OPENCOLLECTIVE_BASE: "https://oc.test/", OPENCOLLECTIVE_API_BASE: "https://api.oc.test" })).toMatchObject({
      ocBase: "https://oc.test",
      ocApi: "https://api.oc.test",
    });
  });

  it("the adapter's authorize URL uses staging", () => {
    const oc = openCollectiveAdapter({ OPENCOLLECTIVE_STAGING: "true", OPENCOLLECTIVE_CLIENT_ID: "id" });
    const url = new URL(oc.authorizeUrl({ redirectUri: "https://sponsorkit.test/cb", state: "S", codeChallenge: "C" }));
    expect(url.origin + url.pathname).toBe("https://staging.opencollective.com/oauth/authorize");
  });
});

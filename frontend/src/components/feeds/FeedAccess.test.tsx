import { describe, expect, it } from "vitest";
import { render, screen } from "@testing-library/react";
import { feedAddresses } from "@/lib/feeds";
import type { CalendarFeed } from "@/lib/types";
import { FeedAccess } from "./FeedAccess";

const feed = { id: "f1", name: "Intern", visibility: "PRIVATE" } as CalendarFeed;

describe("feed address without the secret", () => {
  it("has no address and shows a notice instead of a link", () => {
    const addresses = feedAddresses(feed, "https://x.test");
    expect(addresses.web).toBeNull();
    render(<FeedAccess feed={feed} addresses={addresses} withSecret />);
    expect(screen.getByText("Die Adresse ist nur für Berechtigte sichtbar.")).toBeInTheDocument();
    expect(screen.queryByRole("link")).not.toBeInTheDocument();
  });

  it("builds the address with the secret", () => {
    const withSecret = { ...feed, sharedSecret: "abc" };
    expect(feedAddresses(withSecret, "https://x.test").web).toBe(
      "https://x.test/feed/f1?secret=abc",
    );
  });

  it("needs no secret for a club feed", () => {
    expect(feedAddresses({ ...feed, visibility: "CLUB" }, "https://x.test").web).toBe(
      "https://x.test/feed/f1",
    );
  });
});

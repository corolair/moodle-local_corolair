<?php
// This file is part of Moodle - http://moodle.org/
//
// Moodle is free software: you can redistribute it and/or modify
// it under the terms of the GNU General Public License as published by
// the Free Software Foundation, either version 3 of the License, or
// (at your option) any later version.
//
// Moodle is distributed in the hope that it will be useful,
// but WITHOUT ANY WARRANTY; without even the implied warranty of
// MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.  See the
// GNU General Public License for more details.
//
// You should have received a copy of the GNU General Public License
// along with Moodle.  If not, see <http://www.gnu.org/licenses/>.

/**
 * Tests for the plugin callbacks in lib.php.
 *
 * @package   local_corolair
 * @copyright 2025 Raison
 * @license   http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace local_corolair;

use local_corolair\event\remote_request_completed;
use local_corolair\local\environment;
use local_corolair\local\global_assistant_session;
use local_corolair\local\widget_course_list;
use local_corolair\local\widget_policy;

defined('MOODLE_INTERNAL') || die();

global $CFG;
require_once($CFG->dirroot . '/local/corolair/lib.php');
// Supplies LTI_TOOL_STATE_CONFIGURED, which the tool-type fixtures below need.
require_once($CFG->dirroot . '/mod/lti/locallib.php');

/**
 * Verifies the widget is never rendered, and never requested, unless it should be.
 *
 * local_corolair_render_embed_script() posts the current user's identity to Raison
 * before it can render anything, so each of its guards is the difference between "no
 * widget" and "this user's email and name were sent to a third party". Every test here
 * asserts the absence of the audit event as well as the absence of output: returning an
 * empty string after making the request would look identical otherwise.
 */
final class lib_test extends \advanced_testcase {
    /**
     * Assert the callback rendered nothing and contacted nobody.
     *
     * @param callable $callback Callback that should stay silent.
     * @return void
     */
    private function assert_silent(callable $callback): void {
        $sink = $this->redirectEvents();
        $output = $callback();
        $events = $sink->get_events();
        $sink->close();

        $this->assertSame('', $output);
        foreach ($events as $event) {
            $this->assertNotInstanceOf(
                remote_request_completed::class,
                $event,
                'No request may be made on a path that renders nothing.'
            );
        }
    }

    /**
     * Set a usable page URL so the callbacks can read $PAGE->url.
     *
     * @param string $url Page URL, relative to wwwroot.
     * @return void
     */
    private function set_page_url(string $url = '/course/view.php'): void {
        global $PAGE;

        $PAGE->set_url(new \moodle_url($url, ['id' => 1]));
    }

    /**
     * Non-course pages get no widget at all.
     *
     * Organization-wide widgets were retired; only courses carry one.
     *
     * @covers ::local_corolair_render_embed_script
     * @return void
     */
    public function test_no_widget_without_a_course(): void {
        $this->resetAfterTest();
        $this->setAdminUser();
        $this->set_page_url();
        set_config('apikey', 'org_test.realsecret', 'local_corolair');

        $this->assert_silent(function () {
            return local_corolair_render_embed_script(0, \context_system::instance());
        });
    }

    /**
     * API key states that mean the site is not connected.
     *
     * @return array[] Data sets of [description, stored value or null to unset].
     */
    public static function unconnected_api_key_provider(): array {
        return [
            'unset' => [null],
            'empty' => [''],
            'placeholder' => ['placeholder'],
            // Seeded in another language than the viewer's, or by a release that still said
            // Corolair: the viewer's own translation of the placeholder matches neither.
            'placeholder in another language' => ['Aucune Clé API Raison'],
            'legacy placeholder' => ['No Corolair Api Key'],
        ];
    }

    /**
     * An unconnected site renders no widget and makes no request.
     *
     * @dataProvider unconnected_api_key_provider
     * @covers ::local_corolair_render_embed_script
     * @param string|null $apikey Stored API key, or null to leave it unset.
     * @return void
     */
    public function test_no_widget_without_a_credential(?string $apikey): void {
        $this->resetAfterTest();
        $this->setAdminUser();
        $this->set_page_url();

        if ($apikey === null) {
            unset_config('apikey', 'local_corolair');
        } else if ($apikey === 'placeholder') {
            set_config('apikey', get_string('noapikey', 'local_corolair'), 'local_corolair');
        } else {
            set_config('apikey', $apikey, 'local_corolair');
        }
        $course = $this->getDataGenerator()->create_course();

        $this->assert_silent(function () use ($course) {
            return local_corolair_render_embed_script(
                (int)$course->id,
                \context_course::instance($course->id)
            );
        });
    }

    /**
     * A guest gets no widget, and their session is never registered with Raison.
     *
     * @covers ::local_corolair_render_embed_script
     * @return void
     */
    public function test_no_widget_for_a_guest(): void {
        $this->resetAfterTest();
        set_config('apikey', 'org_test.realsecret', 'local_corolair');
        $course = $this->getDataGenerator()->create_course();
        $this->setGuestUser();
        $this->set_page_url();

        $this->assert_silent(function () use ($course) {
            return local_corolair_render_embed_script(
                (int)$course->id,
                \context_course::instance($course->id)
            );
        });
    }

    /**
     * A logged-out visitor gets no widget.
     *
     * @covers ::local_corolair_render_embed_script
     * @return void
     */
    public function test_no_widget_when_logged_out(): void {
        $this->resetAfterTest();
        set_config('apikey', 'org_test.realsecret', 'local_corolair');
        $course = $this->getDataGenerator()->create_course();
        $this->setUser(null);
        $this->set_page_url();

        $this->assert_silent(function () use ($course) {
            return local_corolair_render_embed_script(
                (int)$course->id,
                \context_course::instance($course->id)
            );
        });
    }

    /**
     * A front-page activity -- site announcements, typically -- gets no course widget.
     *
     * The front page is a course and its activities live under /mod/, so placement accepts
     * the page; only the course check keeps the viewer's identity from being sent for a
     * course that can never have a tutor. With the global assistant off, nothing else may
     * take its place.
     *
     * @covers ::local_corolair_before_footer
     * @covers ::local_corolair_render_embed_script
     * @return void
     */
    public function test_front_page_activity_makes_no_request(): void {
        global $SITE;

        $this->resetAfterTest();
        $this->setAdminUser();
        set_config('apikey', 'org_test.realsecret', 'local_corolair');
        $this->seed_course_list([], 'org_test.realsecret');
        $this->set_course_page($SITE, '/mod/forum/view.php');

        $this->assert_silent(function () {
            return local_corolair_before_footer();
        });
        $this->assert_silent(function () {
            return local_corolair_render_embed_script(SITEID, \context_course::instance(SITEID));
        });
    }

    /**
     * Cache a fresh course list, the way a successful refresh would, without a request.
     *
     * @param int[] $courseids Courses the list names.
     * @param string $apikey API key the list is fetched with.
     * @param array|null $widgetpolicy The `widgetPolicy` Raison sends with it, if any.
     * @return void
     */
    private function seed_course_list(array $courseids, string $apikey, ?array $widgetpolicy = null): void {
        $body = ['courseIds' => array_map('strval', $courseids)];
        if ($widgetpolicy !== null) {
            $body['widgetPolicy'] = $widgetpolicy;
        }
        widget_course_list::allows(0, $apikey, function () use ($body) {
            return [
                'response' => json_encode($body),
                'errno' => 0,
                'httpstatus' => 200,
            ];
        });
    }

    /**
     * A widget policy as widget_policy::effective() returns it.
     *
     * @param bool $hideonraisonexam Whether Raison exam pages keep the widget off.
     * @param string[] $excludedactivities Activity types whose pages keep the widget off.
     * @return array
     */
    private function policy(bool $hideonraisonexam, array $excludedactivities = []): array {
        return ['excludedactivities' => $excludedactivities, 'hideonraisonexam' => $hideonraisonexam];
    }

    /**
     * A course page of a course Raison does not list makes no request.
     *
     * @covers ::local_corolair_before_footer
     * @covers ::local_corolair_render_embed_script
     * @return void
     */
    public function test_unlisted_course_makes_no_request(): void {
        $this->resetAfterTest();
        $this->setAdminUser();
        set_config('apikey', 'org_test.realsecret', 'local_corolair');
        $course = $this->getDataGenerator()->create_course();
        $this->seed_course_list([(int)$course->id + 1000], 'org_test.realsecret');
        $this->set_course_page($course, '/course/view.php');

        $this->assert_silent(function () {
            return local_corolair_before_footer();
        });
    }

    /**
     * An activity page of a course Raison does not list makes no request either.
     *
     * @covers ::local_corolair_before_footer
     * @covers ::local_corolair_render_embed_script
     * @return void
     */
    public function test_unlisted_course_activity_makes_no_request(): void {
        $this->resetAfterTest();
        $this->setAdminUser();
        set_config('apikey', 'org_test.realsecret', 'local_corolair');
        $course = $this->getDataGenerator()->create_course();
        $page = $this->getDataGenerator()->create_module('page', ['course' => $course->id]);
        $this->seed_course_list([(int)$course->id + 1000], 'org_test.realsecret');
        $this->set_activity_page($course, $page, 'page');

        $this->assert_silent(function () {
            return local_corolair_before_footer();
        });
    }

    /**
     * Outside courses, the footer hook renders nothing while the global assistant is off.
     *
     * @covers ::local_corolair_before_footer
     * @return void
     */
    public function test_footer_hook_renders_nothing_without_a_course(): void {
        $this->resetAfterTest();
        $this->setAdminUser();
        set_config('apikey', 'org_test.realsecret', 'local_corolair');
        $this->seed_course_list([], 'org_test.realsecret');
        $this->set_page_url('/my/index.php');

        $this->assert_silent(function () {
            return local_corolair_before_footer();
        });
    }

    /**
     * Return the visible texts of a navigation node's children.
     *
     * @param \navigation_node $node Node to inspect.
     * @return string[]
     */
    private function child_texts(\navigation_node $node): array {
        $texts = [];
        foreach ($node->children as $child) {
            $texts[] = (string)$child->text;
        }
        return $texts;
    }

    /**
     * Run the course navigation callback and capture any accidental output.
     *
     * Navigation callbacks must never echo: early output before DOCTYPE puts the
     * page into quirks mode and TinyMCE refuses to initialize.
     *
     * @param \stdClass $course Course being viewed.
     * @return array{0: \navigation_node, 1: string} Navigation node and captured output.
     */
    private function extend_course_navigation(\stdClass $course): array {
        $navigation = \navigation_node::create('Course administration', null, \navigation_node::TYPE_COURSE);

        ob_start();
        local_corolair_extend_navigation_course(
            $navigation,
            $course,
            \context_course::instance($course->id)
        );
        $output = (string)ob_get_clean();

        return [$navigation, $output];
    }

    /**
     * Point $PAGE at a course so before_footer can resolve course context.
     *
     * @param \stdClass $course Course being viewed.
     * @param string $url Page URL, relative to wwwroot.
     * @return void
     */
    private function set_course_page(\stdClass $course, string $url): void {
        global $PAGE;

        $context = \context_course::instance($course->id);
        $PAGE->set_course($course);
        $PAGE->set_context($context);
        $PAGE->set_url(new \moodle_url($url, ['id' => $course->id]));
    }

    /**
     * Put $PAGE on a single-section page, as Moodle 4.4 and later serve it.
     *
     * @param \stdClass $course Course owning the section.
     * @param int $number Section number.
     * @return void
     */
    private function set_section_page(\stdClass $course, int $number): void {
        global $PAGE;

        $PAGE->set_course($course);
        $PAGE->set_context(\context_course::instance($course->id));
        $PAGE->set_url(new \moodle_url('/course/section.php', ['id' => $this->section_id($course, $number)]));
    }

    /**
     * A trainer gets the course link.
     *
     * @covers ::local_corolair_extend_navigation_course
     * @return void
     */
    public function test_course_navigation_offers_the_link_to_trainers(): void {
        $this->resetAfterTest();
        unset_config('apikey', 'local_corolair');
        $course = $this->getDataGenerator()->create_course();
        $this->setAdminUser();
        $this->set_page_url();

        [$navigation] = $this->extend_course_navigation($course);

        $this->assertContains(
            get_string('coursenodetitle', 'local_corolair'),
            $this->child_texts($navigation)
        );
    }

    /**
     * A learner without the capability does not get the course link.
     *
     * @covers ::local_corolair_extend_navigation_course
     * @return void
     */
    public function test_course_navigation_hides_the_link_from_learners(): void {
        $this->resetAfterTest();
        unset_config('apikey', 'local_corolair');
        $course = $this->getDataGenerator()->create_course();
        $user = $this->getDataGenerator()->create_user();
        $this->getDataGenerator()->enrol_user((int)$user->id, (int)$course->id, 'student');
        $this->setUser($user);
        $this->set_page_url();

        [$navigation] = $this->extend_course_navigation($course);

        $this->assertNotContains(
            get_string('coursenodetitle', 'local_corolair'),
            $this->child_texts($navigation)
        );
    }

    /**
     * Give a new user the plugin-owned role at a context, and sign them in.
     *
     * @param \context $context Context to assign the role at.
     * @return \stdClass The signed-in user.
     */
    private function signed_in_corolair_manager(\context $context): \stdClass {
        global $DB;

        $roleid = (int)$DB->get_field(
            'role',
            'id',
            ['shortname' => \local_corolair\local\role_provisioner::SHORTNAME],
            MUST_EXIST
        );
        $user = $this->getDataGenerator()->create_user();
        role_assign($roleid, $user->id, $context->id);
        $this->setUser($user);

        return $user;
    }

    /**
     * Run the front-page navigation callback the way Moodle does.
     *
     * Moodle passes the front-page *course* context here, not the system context; the
     * callback is expected to ignore it. Reproducing that faithfully is the whole point.
     *
     * @return array The texts of the resulting child nodes.
     */
    private function front_page_node_texts(): array {
        global $SITE;

        $parent = \navigation_node::create('Front page', null, \navigation_node::TYPE_COURSE);
        local_corolair_extend_navigation_frontpage($parent, $SITE, \context_course::instance($SITE->id));

        return $this->child_texts($parent);
    }

    /**
     * A course-level Raison Manager gets the course link.
     *
     * @covers ::local_corolair_extend_navigation_course
     * @return void
     */
    public function test_course_navigation_offers_the_link_to_a_course_level_manager(): void {
        $this->resetAfterTest();
        unset_config('apikey', 'local_corolair');
        $course = $this->getDataGenerator()->create_course();
        $this->signed_in_corolair_manager(\context_course::instance($course->id));
        $this->set_page_url();

        [$navigation] = $this->extend_course_navigation($course);

        $this->assertContains(
            get_string('coursenodetitle', 'local_corolair'),
            $this->child_texts($navigation)
        );
    }

    /**
     * A course-level Raison Manager does not get the front-page link.
     *
     * The front-page link opens the site-wide launch, which is authorised at system context.
     * Gating it on the context Moodle hands the callback -- the front-page course -- would
     * offer it to someone the page then refuses, which is the dead link this change removes.
     *
     * @covers ::local_corolair_extend_navigation_frontpage
     * @return void
     */
    public function test_frontpage_navigation_hides_the_link_from_a_course_level_manager(): void {
        $this->resetAfterTest();
        unset_config('apikey', 'local_corolair');
        $course = $this->getDataGenerator()->create_course();
        $this->signed_in_corolair_manager(\context_course::instance($course->id));

        $this->assertNotContains(
            get_string('frontpagenodetitle', 'local_corolair'),
            $this->front_page_node_texts()
        );
    }

    /**
     * A role held only on Site home offers no front-page link either.
     *
     * Site home is a course, so this assignment satisfies the context Moodle passes in while
     * satisfying nothing the launch behind the link requires.
     *
     * @covers ::local_corolair_extend_navigation_frontpage
     * @return void
     */
    public function test_frontpage_navigation_hides_the_link_from_a_front_page_manager(): void {
        global $SITE;

        $this->resetAfterTest();
        unset_config('apikey', 'local_corolair');
        $this->signed_in_corolair_manager(\context_course::instance($SITE->id));

        // The gate this replaced. Asserting it holds is what makes the assertion below a
        // regression test rather than a restatement: this user satisfies the context Moodle
        // passes the callback, so checking that context is exactly what produced the link
        // that trainer.php then refused.
        $this->assertTrue(has_capability(
            \local_corolair\local\launch_access::CAPABILITY,
            \context_course::instance($SITE->id)
        ));

        $this->assertNotContains(
            get_string('frontpagenodetitle', 'local_corolair'),
            $this->front_page_node_texts()
        );
    }

    /**
     * A site-wide Raison Manager gets both links.
     *
     * @covers ::local_corolair_extend_navigation_course
     * @covers ::local_corolair_extend_navigation_frontpage
     * @return void
     */
    public function test_navigation_offers_both_links_to_a_system_level_manager(): void {
        $this->resetAfterTest();
        unset_config('apikey', 'local_corolair');
        $course = $this->getDataGenerator()->create_course();
        $this->signed_in_corolair_manager(\context_system::instance());
        $this->set_page_url();

        [$navigation] = $this->extend_course_navigation($course);

        $this->assertContains(
            get_string('coursenodetitle', 'local_corolair'),
            $this->child_texts($navigation)
        );
        $this->assertContains(
            get_string('frontpagenodetitle', 'local_corolair'),
            $this->front_page_node_texts()
        );
    }

    /**
     * Course navigation never flushes embed HTML (preserves standards mode).
     *
     * @covers ::local_corolair_extend_navigation_course
     * @return void
     */
    public function test_course_navigation_never_echoes_the_widget(): void {
        $this->resetAfterTest();
        $course = $this->getDataGenerator()->create_course();
        $this->setAdminUser();
        set_config('apikey', 'org_test.realsecret', 'local_corolair');
        $this->set_course_page($course, '/course/view.php');

        $sink = $this->redirectEvents();
        [, $output] = $this->extend_course_navigation($course);
        $events = $sink->get_events();
        $sink->close();

        $this->assertSame('', $output);
        foreach ($events as $event) {
            $this->assertNotInstanceOf(remote_request_completed::class, $event);
        }
    }

    /**
     * An excluded activity module suppresses the widget entirely.
     *
     * The exclusion has to short-circuit before the session request, not merely discard
     * its result: an administrator who excludes /mod/quiz/ is saying that no identity
     * should be sent to Raison from quiz pages at all. The course is listed, so the only thing
     * standing between this page and the session request is the policy Raison sent.
     *
     * @covers ::local_corolair_before_footer
     * @covers ::local_corolair_widget_policy_allows
     * @return void
     */
    public function test_excluded_module_makes_no_request(): void {
        $this->resetAfterTest();
        $course = $this->getDataGenerator()->create_course();
        $this->setAdminUser();
        widget_policy::forget_legacy();
        set_config('apikey', 'org_test.realsecret', 'local_corolair');
        $this->seed_course_list([(int)$course->id], 'org_test.realsecret', [
            'excludedActivities' => ['quiz', 'forum'],
            'hideOnRaisonExams' => true,
        ]);
        $this->set_course_page($course, '/mod/quiz/view.php');

        $this->assert_silent(function () {
            return local_corolair_before_footer();
        });

        [$navigation] = $this->extend_course_navigation($course);
        $this->assertContains(
            get_string('coursenodetitle', 'local_corolair'),
            $this->child_texts($navigation),
            'Excluding a module hides the widget, not the trainer link.'
        );
    }

    /**
     * A site's own former exclusion still applies until Raison has taken it over.
     *
     * The policy Raison sends excludes nothing here, as it would for an organization that has
     * not received this site's settings yet; the site keeps behaving as it did before 1.9.20.
     *
     * @covers ::local_corolair_before_footer
     * @covers \local_corolair\local\widget_policy::effective
     * @return void
     */
    public function test_former_exclusion_applies_until_handed_over(): void {
        $this->resetAfterTest();
        $course = $this->getDataGenerator()->create_course();
        $this->setAdminUser();
        set_config('apikey', 'org_test.realsecret', 'local_corolair');
        set_config('excludedmods', 'quiz, forum', 'local_corolair');
        $this->seed_course_list([(int)$course->id], 'org_test.realsecret', [
            'excludedActivities' => [],
            'hideOnRaisonExams' => true,
        ]);
        $this->set_course_page($course, '/mod/quiz/view.php');

        $this->assert_silent(function () {
            return local_corolair_before_footer();
        });
    }

    /**
     * An excluded activity type keeps the widget off its pages, and only its pages.
     *
     * @covers ::local_corolair_widget_policy_allows
     * @return void
     */
    public function test_excluded_activity_type_is_matched_by_its_pages(): void {
        $this->resetAfterTest();
        $this->setAdminUser();

        $course = $this->getDataGenerator()->create_course();
        $page = $this->getDataGenerator()->create_module('page', ['course' => $course->id]);
        $this->set_activity_page($course, $page, 'page');

        $this->assertFalse($this->widget_placement($course, $this->policy(true, ['page'])));
        $this->assertTrue($this->widget_placement($course, $this->policy(true, ['quiz'])));
        // A type whose name is the start of another's is not that other type.
        $this->assertTrue($this->widget_placement($course, $this->policy(true, ['pag'])));
    }

    /**
     * A page that is neither a course view nor an activity renders no widget.
     *
     * @covers ::local_corolair_before_footer
     * @covers ::local_corolair_course_widget_placement
     * @return void
     */
    public function test_unrelated_page_renders_no_widget(): void {
        $this->resetAfterTest();
        $course = $this->getDataGenerator()->create_course();
        $this->setAdminUser();
        set_config('apikey', 'org_test.realsecret', 'local_corolair');
        $this->set_course_page($course, '/my/index.php');

        $this->assert_silent(function () {
            return local_corolair_before_footer();
        });
    }

    /**
     * A single-section page keeps the widget, as the course view it replaced did.
     *
     * From Moodle 4.4 every section link in core leads to course/section.php, whose id is the
     * section's rather than the course's. Matching course/view.php alone left the assistant
     * off a page learners reach all the time.
     *
     * Asserted on the placement helper, not the footer callback. A page that renders the widget
     * reaches the session request in local_corolair_render_embed_script(), and this suite makes
     * no network calls.
     *
     * @covers ::local_corolair_course_widget_placement
     * @return void
     */
    public function test_section_page_keeps_the_widget(): void {
        $this->resetAfterTest();
        $this->setAdminUser();

        $course = $this->getDataGenerator()->create_course();
        $this->set_section_page($course, 1);

        $this->assertTrue($this->widget_placement($course));
    }

    /**
     * A trainer gets the front-page link, and a learner does not.
     *
     * @covers ::local_corolair_extend_navigation_frontpage
     * @return void
     */
    public function test_frontpage_navigation_is_capability_gated(): void {
        global $SITE;

        $this->resetAfterTest();
        unset_config('apikey', 'local_corolair');
        $context = \context_course::instance($SITE->id);
        $title = get_string('frontpagenodetitle', 'local_corolair');

        $this->setAdminUser();
        $fortrainer = \navigation_node::create('Front page', null, \navigation_node::TYPE_COURSE);
        local_corolair_extend_navigation_frontpage($fortrainer, $SITE, $context);
        $this->assertContains($title, $this->child_texts($fortrainer));

        $user = $this->getDataGenerator()->create_user();
        $this->setUser($user);
        $forlearner = \navigation_node::create('Front page', null, \navigation_node::TYPE_COURSE);
        local_corolair_extend_navigation_frontpage($forlearner, $SITE, $context);
        $this->assertNotContains($title, $this->child_texts($forlearner));
    }

    /**
     * The course link is removed again if the capability is lost.
     *
     * find() matches on the node key, so this only works because the node is created with
     * one; without it the removal branch could never locate the node.
     *
     * @covers ::local_corolair_extend_navigation_course
     * @return void
     */
    public function test_course_link_is_removed_without_the_capability(): void {
        $this->resetAfterTest();
        unset_config('apikey', 'local_corolair');
        $course = $this->getDataGenerator()->create_course();
        $context = \context_course::instance($course->id);
        $title = get_string('coursenodetitle', 'local_corolair');

        $this->setAdminUser();
        $navigation = \navigation_node::create('Course administration', null, \navigation_node::TYPE_COURSE);
        local_corolair_extend_navigation_course($navigation, $course, $context);
        $this->assertContains($title, $this->child_texts($navigation));

        // Run twice for the same user: the node must not be added a second time.
        local_corolair_extend_navigation_course($navigation, $course, $context);
        $this->assertCount(1, array_keys($this->child_texts($navigation), $title));

        // The same tree, now rendered for someone without the capability.
        $this->setUser($this->getDataGenerator()->create_user());
        local_corolair_extend_navigation_course($navigation, $course, $context);

        $this->assertNotContains($title, $this->child_texts($navigation));
    }

    /**
     * The front-page link is removed again if the capability is lost.
     *
     * Like the course node, this one is created with an explicit key, so find() can
     * locate it and the removal branch works.
     *
     * @covers ::local_corolair_extend_navigation_frontpage
     * @return void
     */
    public function test_frontpage_link_is_removed_without_the_capability(): void {
        global $SITE;

        $this->resetAfterTest();
        unset_config('apikey', 'local_corolair');
        $context = \context_course::instance($SITE->id);
        $title = get_string('frontpagenodetitle', 'local_corolair');

        $this->setAdminUser();
        $navigation = \navigation_node::create('Front page', null, \navigation_node::TYPE_COURSE);
        local_corolair_extend_navigation_frontpage($navigation, $SITE, $context);
        $this->assertContains($title, $this->child_texts($navigation));

        // The same tree, now rendered for someone without the capability.
        $user = $this->getDataGenerator()->create_user();
        $this->setUser($user);
        local_corolair_extend_navigation_frontpage($navigation, $SITE, $context);

        $this->assertNotContains($title, $this->child_texts($navigation));
    }

    /**
     * Saving the rotation setting queues exactly one task and records who changed it.
     *
     * The task deliberately carries no payload, so repeated saves collapse into the single
     * pending record rather than queueing a rotation per click. Nothing about the desired
     * state travels in it either -- the task re-reads the configuration when it runs, which
     * is what makes toggling the setting back and forth safe.
     *
     * @covers ::local_corolair_disabletokenrotation_updated
     * @return void
     */
    public function test_rotation_setting_callback_queues_one_task(): void {
        global $DB;

        $this->resetAfterTest();
        $this->setAdminUser();
        set_config('disabletokenrotation', 1, 'local_corolair');

        $sink = $this->redirectEvents();
        local_corolair_disabletokenrotation_updated('s_local_corolair_disabletokenrotation');
        local_corolair_disabletokenrotation_updated('s_local_corolair_disabletokenrotation');
        $events = $sink->get_events();
        $sink->close();

        $this->assertSame(
            1,
            $DB->count_records(
                'task_adhoc',
                ['classname' => '\local_corolair\task\retry_webservice_token_rotation_task']
            )
        );

        $actions = [];
        foreach ($events as $event) {
            if ($event instanceof \local_corolair\event\webservice_token_lifecycle) {
                $actions[] = $event->other['action'];
            }
        }
        $this->assertSame(['rotation_disabled', 'rotation_disabled'], $actions);
    }

    /**
     * A tool type that launches from Raison.
     *
     * The launch URL is built from environment rather than written out: every host in this
     * plugin is a property of the deployment, and plugin_definition_test scans tests/ for
     * literals just as it scans everything else.
     *
     * @return int {lti_types}.id
     */
    private function raison_tool_type(): int {
        // The stored default belongs to whichever environment the test database was installed
        // under, which is not necessarily this tree's. Pin it, as exam_placement_test does.
        set_config('ltitoolhost', environment::host('services'), 'local_corolair');

        return $this->getDataGenerator()->get_plugin_generator('mod_lti')->create_tool_types([
            'name' => 'Raison exam tool',
            'baseurl' => environment::url('services', 'integration/lti/launch'),
            'state' => LTI_TOOL_STATE_CONFIGURED,
        ]);
    }

    /**
     * Put $PAGE on an activity's view page, the way mod/lti/view.php does.
     *
     * set_course_page() above cannot be reused: it fixes the URL id to the course id and never
     * calls set_cm(), so $PAGE->cm stays null and the activity is invisible to the callback.
     *
     * @param \stdClass $course Course owning the activity.
     * @param \stdClass $module Module record as returned by the data generator.
     * @param string $modname Activity module short name.
     * @return void
     */
    private function set_activity_page(\stdClass $course, \stdClass $module, string $modname): void {
        global $PAGE;

        $cm = get_coursemodule_from_id($modname, $module->cmid, $course->id, false, MUST_EXIST);
        $PAGE->set_cm($cm, $course);
        $PAGE->set_url(new \moodle_url('/mod/' . $modname . '/view.php', ['id' => $module->cmid]));
    }

    /**
     * The placement this plugin created is recognised, and suppresses the widget.
     *
     * Asserted through the footer callback rather than the placement helper, because the point
     * is not only that nothing renders: the learner's name and email must not reach Raison from
     * an exam page either, and returning an empty string after making that request would look
     * identical from the outside.
     *
     * @covers ::local_corolair_before_footer
     * @covers ::local_corolair_course_widget_placement
     * @covers ::local_corolair_widget_policy_allows
     * @return void
     */
    public function test_raison_placement_makes_no_request(): void {
        $this->resetAfterTest();
        $this->setAdminUser();
        widget_policy::forget_legacy();
        set_config('apikey', 'org_test.realsecret', 'local_corolair');

        $course = $this->getDataGenerator()->create_course();
        $typeid = $this->raison_tool_type();
        $created = \local_corolair\external\create_exam_placement::execute(
            (int)$course->id,
            (int)$this->section_id($course, 1),
            $typeid,
            'Final exam'
        );
        $module = (object)['cmid' => $created['coursemoduleid']];
        $this->seed_course_list([(int)$course->id], 'org_test.realsecret', [
            'excludedActivities' => [],
            'hideOnRaisonExams' => true,
        ]);
        $this->set_activity_page($course, $module, 'lti');

        $this->assert_silent(function () {
            return local_corolair_before_footer();
        });
    }

    /**
     * An activity nobody recorded is still recognised by the host its tool launches from.
     *
     * This is the case the ownership table cannot answer: exams placed before the table
     * existed were deliberately not back-filled, and a teacher can add the Raison tool by hand
     * at any time. Neither has a row, and both are exams.
     *
     * @covers ::local_corolair_before_footer
     * @covers ::local_corolair_course_widget_placement
     * @covers ::local_corolair_widget_policy_allows
     * @return void
     */
    public function test_unrecorded_raison_tool_makes_no_request(): void {
        $this->resetAfterTest();
        $this->setAdminUser();
        widget_policy::forget_legacy();
        set_config('apikey', 'org_test.realsecret', 'local_corolair');

        $course = $this->getDataGenerator()->create_course();
        $typeid = $this->raison_tool_type();
        $module = $this->getDataGenerator()->create_module('lti', [
            'course' => $course->id,
            'section' => 1,
            'typeid' => $typeid,
        ]);
        $this->seed_course_list([(int)$course->id], 'org_test.realsecret', [
            'excludedActivities' => [],
            'hideOnRaisonExams' => true,
        ]);
        $this->set_activity_page($course, $module, 'lti');

        $this->assert_silent(function () {
            return local_corolair_before_footer();
        });
    }

    /**
     * An instance configured by URL rather than from a tool type is recognised too.
     *
     * mod/lti/view.php resolves that shape with lti_get_tool_by_url_match(); the launch URL on
     * the instance answers the same question here.
     *
     * @covers ::local_corolair_course_widget_placement
     * @covers ::local_corolair_widget_policy_allows
     * @return void
     */
    public function test_raison_tool_url_without_a_type_is_recognised(): void {
        $this->resetAfterTest();
        $this->setAdminUser();

        $course = $this->getDataGenerator()->create_course();
        set_config('ltitoolhost', environment::host('services'), 'local_corolair');
        $module = $this->getDataGenerator()->create_module('lti', [
            'course' => $course->id,
            'section' => 1,
            'toolurl' => environment::url('services', 'integration/lti/launch'),
        ]);
        $this->set_activity_page($course, $module, 'lti');

        $this->assertFalse($this->widget_placement($course, $this->policy(true)));
    }

    /**
     * Another vendor's External tool keeps its assistant.
     *
     * The whole point of the setting: excluding "lti" wholesale was the only option before, and
     * it took the assistant off every tool on the site.
     *
     * Asserted on the placement helper, not the footer callback. A page that renders the widget
     * reaches the session request in local_corolair_render_embed_script(), and this suite makes
     * no network calls.
     *
     * @covers ::local_corolair_course_widget_placement
     * @covers ::local_corolair_widget_policy_allows
     * @return void
     */
    public function test_foreign_lti_activity_keeps_the_widget(): void {
        $this->resetAfterTest();
        $this->setAdminUser();

        $course = $this->getDataGenerator()->create_course();
        $this->raison_tool_type();
        $foreign = $this->getDataGenerator()->get_plugin_generator('mod_lti')->create_tool_types([
            'name' => 'Unrelated tool',
            'baseurl' => 'https://tool.example.com/launch',
            'state' => LTI_TOOL_STATE_CONFIGURED,
        ]);
        $module = $this->getDataGenerator()->create_module('lti', [
            'course' => $course->id,
            'section' => 1,
            'typeid' => $foreign,
        ]);
        $this->set_activity_page($course, $module, 'lti');

        $this->assertTrue($this->widget_placement($course, $this->policy(true)));
    }

    /**
     * An organization that turns exam hiding off in Raison gets the assistant back on exam pages.
     *
     * @covers ::local_corolair_course_widget_placement
     * @covers ::local_corolair_widget_policy_allows
     * @covers \local_corolair\local\widget_policy::effective
     * @return void
     */
    public function test_disabling_the_setting_restores_the_widget(): void {
        $this->resetAfterTest();
        $this->setAdminUser();

        $course = $this->getDataGenerator()->create_course();
        $typeid = $this->raison_tool_type();
        $module = $this->getDataGenerator()->create_module('lti', [
            'course' => $course->id,
            'section' => 1,
            'typeid' => $typeid,
        ]);
        $this->set_activity_page($course, $module, 'lti');

        $this->assertTrue($this->widget_placement($course, $this->policy(false)));
    }

    /**
     * A non-LTI activity is never a Raison exam, whatever the setting says.
     *
     * @covers ::local_corolair_course_widget_placement
     * @covers ::local_corolair_widget_policy_allows
     * @return void
     */
    public function test_non_lti_activity_keeps_the_widget(): void {
        $this->resetAfterTest();
        $this->setAdminUser();

        $course = $this->getDataGenerator()->create_course();
        $module = $this->getDataGenerator()->create_module('page', [
            'course' => $course->id,
            'section' => 1,
        ]);
        $this->set_activity_page($course, $module, 'page');

        $this->assertTrue($this->widget_placement($course, $this->policy(true)));
    }

    /**
     * With no policy from Raison and no former setting left, a real exam page is still protected.
     *
     * That is the state of a site whose backend sent no policy (an older one, or a first fetch
     * that failed) after its former settings were handed over: not knowing must not be what puts
     * the assistant on an exam page.
     *
     * @covers ::local_corolair_course_widget_placement
     * @covers ::local_corolair_widget_policy_allows
     * @covers \local_corolair\local\widget_policy::effective
     * @return void
     */
    public function test_absent_setting_still_suppresses_the_widget(): void {
        $this->resetAfterTest();
        $this->setAdminUser();

        $course = $this->getDataGenerator()->create_course();
        $typeid = $this->raison_tool_type();
        $module = $this->getDataGenerator()->create_module('lti', [
            'course' => $course->id,
            'section' => 1,
            'typeid' => $typeid,
        ]);
        $this->set_activity_page($course, $module, 'lti');
        widget_policy::forget_legacy();

        $this->assertFalse($this->widget_placement($course));
    }

    /**
     * A secure launch URL is recognised even when the plain one is not.
     *
     * lti_launch_tool() prefers securetoolurl over toolurl whenever the request is over SSL, so
     * an instance carrying an http toolurl and an https securetoolurl launches from the secure
     * one. Reading only toolurl would leave the assistant on that exam.
     *
     * @covers ::local_corolair_course_widget_placement
     * @covers ::local_corolair_widget_policy_allows
     * @return void
     */
    public function test_secure_tool_url_is_recognised(): void {
        $this->resetAfterTest();
        $this->setAdminUser();
        set_config('ltitoolhost', environment::host('services'), 'local_corolair');

        $course = $this->getDataGenerator()->create_course();
        $module = $this->getDataGenerator()->create_module('lti', [
            'course' => $course->id,
            'section' => 1,
            'toolurl' => 'http://' . environment::host('services') . '/integration/lti/launch',
            'securetoolurl' => environment::url('services', 'integration/lti/launch'),
        ]);
        $this->set_activity_page($course, $module, 'lti');

        $this->assertFalse($this->widget_placement($course, $this->policy(true)));
    }

    /**
     * A tool reachable only over http is not a Raison tool.
     *
     * url_host() accepts https alone, which is what stops a look-alike launch URL on the right
     * host from passing. Asserted so the rule is recorded rather than incidental.
     *
     * @covers ::local_corolair_course_widget_placement
     * @covers ::local_corolair_widget_policy_allows
     * @return void
     */
    public function test_plain_http_tool_is_not_recognised(): void {
        $this->resetAfterTest();
        $this->setAdminUser();
        set_config('ltitoolhost', environment::host('services'), 'local_corolair');

        $course = $this->getDataGenerator()->create_course();
        $module = $this->getDataGenerator()->create_module('lti', [
            'course' => $course->id,
            'section' => 1,
            'toolurl' => 'http://' . environment::host('services') . '/integration/lti/launch',
        ]);
        $this->set_activity_page($course, $module, 'lti');

        $this->assertTrue($this->widget_placement($course, $this->policy(true)));
    }

    /**
     * The course page keeps its assistant even when the course holds an exam.
     *
     * Guards the ordering in local_corolair_course_widget_placement(): the suppression is about
     * the page being viewed, not about the course containing an exam somewhere.
     *
     * @covers ::local_corolair_course_widget_placement
     * @covers ::local_corolair_widget_policy_allows
     * @return void
     */
    public function test_course_page_keeps_the_widget_when_the_course_holds_an_exam(): void {
        $this->resetAfterTest();
        $this->setAdminUser();

        $course = $this->getDataGenerator()->create_course();
        $typeid = $this->raison_tool_type();
        $this->getDataGenerator()->create_module('lti', [
            'course' => $course->id,
            'section' => 1,
            'typeid' => $typeid,
        ]);
        $this->set_course_page($course, '/course/view.php');

        $this->assertTrue($this->widget_placement($course, $this->policy(true)));
    }

    /**
     * An identifier that resolves to nothing is answered, not thrown at.
     *
     * The never-throws contract is the whole reason is_raison_activity() reads without
     * MUST_EXIST, and it runs while a learner's page is being rendered.
     *
     * @covers \local_corolair\local\placement_registry::is_raison_activity
     * @return void
     */
    public function test_unknown_activity_is_not_raison(): void {
        $this->resetAfterTest();

        $this->assertFalse(\local_corolair\local\placement_registry::is_raison_activity(-1));
    }

    /**
     * The ownership row answers on its own, after the activity is gone.
     *
     * A teacher can delete the activity through the Moodle interface at any time, which leaves
     * the row behind. The first branch must not depend on the {lti} row still being there.
     *
     * @covers \local_corolair\local\placement_registry::is_raison_activity
     * @return void
     */
    public function test_ownership_row_outlives_the_activity(): void {
        $this->resetAfterTest();
        $this->setAdminUser();

        $course = $this->getDataGenerator()->create_course();
        $typeid = $this->raison_tool_type();
        $created = \local_corolair\external\create_exam_placement::execute(
            (int)$course->id,
            (int)$this->section_id($course, 1),
            $typeid,
            'Final exam'
        );

        course_delete_module((int)$created['coursemoduleid']);

        $this->assertTrue(
            \local_corolair\local\placement_registry::is_raison_activity((int)$created['ltiinstanceid'])
        );
    }

    /**
     * Run the placement decision for the page $PAGE is currently on: its kind, then the policy.
     *
     * @param \stdClass $course Course owning the page.
     * @param array|null $policy Policy to apply, or null for what widget_policy::effective() picks
     *      when Raison sent none.
     * @return bool Whether to render the widget.
     */
    private function widget_placement(\stdClass $course, ?array $policy = null): bool {
        global $PAGE;

        return local_corolair_course_widget_placement($PAGE->url, (int)$course->id)
            && local_corolair_widget_policy_allows($PAGE->url, $PAGE->cm, $policy ?? widget_policy::effective(null));
    }

    /**
     * The {course_sections}.id of a section number in a course.
     *
     * @param \stdClass $course Course to look in.
     * @param int $number Section number.
     * @return int {course_sections}.id
     */
    private function section_id(\stdClass $course, int $number): int {
        global $DB;

        return (int)$DB->get_field('course_sections', 'id', [
            'course' => $course->id,
            'section' => $number,
        ], MUST_EXIST);
    }

    /**
     * Cache a fresh course list with the global assistant switched on, without a request.
     *
     * @param int[] $courseids Courses that have their own assistant.
     * @param string[] $excludedpages Pages Raison keeps the global assistant off.
     * @param array|null $widgetpolicy The `widgetPolicy` Raison sends with it, if any.
     * @return void
     */
    private function seed_global_assistant(array $courseids, array $excludedpages = [], ?array $widgetpolicy = null): void {
        $body = [
            'courseIds' => array_map('strval', $courseids),
            'globalAssistant' => ['excludedPages' => $excludedpages],
        ];
        if ($widgetpolicy !== null) {
            $body['widgetPolicy'] = $widgetpolicy;
        }
        widget_course_list::allows(0, 'org_test.realsecret', function () use ($body) {
            return ['response' => json_encode($body), 'errno' => 0, 'httpstatus' => 200];
        });
    }

    /**
     * Store Raison's yes for this person, the way a first request would, without a request.
     *
     * Every global assistant test seeds a yes, so that a guard failing to stop a page shows up
     * as a rendered assistant rather than as a request leaving the test.
     *
     * @param \stdClass $user Person viewing the page.
     * @return void
     */
    private function seed_global_yes(\stdClass $user): void {
        $answer = global_assistant_session::get(
            $user,
            'org_test.realsecret',
            \context_system::instance(),
            function () {
                return [
                    'response' => json_encode([
                        'access' => true,
                        'token' => 'global-token',
                        'expiresIn' => 1800,
                        'organizationId' => 'org_abc',
                        'reuseFor' => 1500,
                    ]),
                    'errno' => 0,
                    'httpstatus' => 200,
                ];
            }
        );
        $this->assertNotNull($answer, 'Precondition: the yes must be stored.');
    }

    /**
     * A signed-in learner Raison said yes for, with the global assistant on.
     *
     * @param string[] $excludedpages Pages Raison keeps the global assistant off.
     * @param int[] $courseids Courses that have their own assistant.
     * @param array|null $widgetpolicy The `widgetPolicy` Raison sends, if any.
     * @return \stdClass The learner.
     */
    private function learner_with_global_assistant(
        array $excludedpages = [],
        array $courseids = [],
        ?array $widgetpolicy = null
    ): \stdClass {
        set_config('apikey', 'org_test.realsecret', 'local_corolair');
        widget_policy::forget_legacy();
        $this->seed_global_assistant($courseids, $excludedpages, $widgetpolicy);
        $user = $this->getDataGenerator()->create_user();
        $this->setUser($user);
        $this->seed_global_yes($user);
        return $user;
    }

    /**
     * Assert the callback rendered the global assistant without contacting anybody.
     *
     * The course goes on the tag for the widget only: the stored answer is reused, so naming
     * a course never sends anything to Raison from the server.
     *
     * @param callable $callback Callback that should render it.
     * @param int|null $courseid The course the tag must name, or null for none.
     * @return void
     */
    private function assert_global_assistant(callable $callback, ?int $courseid = null): void {
        $sink = $this->redirectEvents();
        $output = $callback();
        $events = $sink->get_events();
        $sink->close();

        $this->assertStringContainsString('data-organization-id="org_abc"', $output);
        $this->assertStringContainsString('data-user-token="global-token"', $output);
        $this->assertStringNotContainsString('data-super', $output);
        if ($courseid === null) {
            $this->assertStringNotContainsString('data-moodle-course-id', $output);
        } else {
            $this->assertStringContainsString('data-moodle-course-id="' . $courseid . '"', $output);
        }
        foreach ($events as $event) {
            $this->assertNotInstanceOf(remote_request_completed::class, $event, 'The stored answer should have been used.');
        }
    }

    /**
     * Outside courses, the global assistant renders from Raison's stored yes.
     *
     * @covers ::local_corolair_before_footer
     * @covers ::local_corolair_render_global_assistant
     * @return void
     */
    public function test_global_assistant_outside_courses(): void {
        $this->resetAfterTest();
        $this->learner_with_global_assistant();
        $this->set_page_url('/my/index.php');

        $this->assert_global_assistant(function () {
            return local_corolair_before_footer();
        });
    }

    /**
     * A course without its own assistant gets the global one on its course page, naming the course.
     *
     * @covers ::local_corolair_before_footer
     * @covers ::local_corolair_render_global_assistant
     * @return void
     */
    public function test_course_without_an_assistant_gets_the_global_one(): void {
        $this->resetAfterTest();
        $course = $this->getDataGenerator()->create_course();
        $this->learner_with_global_assistant([], [(int)$course->id + 1000]);
        $this->set_course_page($course, '/course/view.php');

        $this->assert_global_assistant(function () {
            return local_corolair_before_footer();
        }, (int)$course->id);
    }

    /**
     * The site front page is outside courses: the global assistant there names no course.
     *
     * @covers ::local_corolair_before_footer
     * @covers ::local_corolair_render_global_assistant
     * @return void
     */
    public function test_front_page_names_no_course(): void {
        $this->resetAfterTest();
        $this->learner_with_global_assistant();
        $this->set_course_page(get_site(), '/index.php');

        $this->assert_global_assistant(function () {
            return local_corolair_before_footer();
        });
    }

    /**
     * In a course, the global assistant takes only the course assistant's places.
     *
     * @covers ::local_corolair_before_footer
     * @return void
     */
    public function test_global_assistant_keeps_to_the_course_assistants_places(): void {
        $this->resetAfterTest();
        $course = $this->getDataGenerator()->create_course();
        $this->learner_with_global_assistant();
        $this->set_course_page($course, '/user/index.php');

        $this->assert_silent(function () {
            return local_corolair_before_footer();
        });
    }

    /**
     * A course with its own assistant never falls back to the global one, even when its own fails.
     *
     * Raison's answer for the course session is a malformed body, so the course widget renders
     * nothing; the global assistant, which would render if reached, must not take its place.
     *
     * @covers ::local_corolair_before_footer
     * @return void
     */
    public function test_course_with_an_assistant_never_shows_the_global_one(): void {
        global $CFG;

        $this->resetAfterTest();
        $course = $this->getDataGenerator()->create_course();
        $this->learner_with_global_assistant([], [(int)$course->id]);
        $this->set_course_page($course, '/course/view.php');
        // Answer the course session request locally; the dead proxy refuses anything else.
        $CFG->proxyhost = '127.0.0.1';
        $CFG->proxyport = 1;
        $CFG->proxytype = 'HTTP';
        $CFG->proxybypass = '';
        \curl::mock_response('{}');

        $this->assertSame('', local_corolair_before_footer());
    }

    /**
     * Pages Raison excludes keep it off, by page type or by path.
     *
     * @covers ::local_corolair_render_global_assistant
     * @return void
     */
    public function test_excluded_pages_keep_it_off(): void {
        global $PAGE;

        $this->resetAfterTest();
        $this->learner_with_global_assistant(['user-*', '/my/courses.php']);

        $this->set_page_url('/user/profile.php');
        $PAGE->set_pagetype('user-profile');
        $this->assert_silent(function () {
            return local_corolair_before_footer();
        });

        $this->set_page_url('/my/courses.php');
        $PAGE->set_pagetype('my-index');
        $this->assert_silent(function () {
            return local_corolair_before_footer();
        });

        // The dashboard shares My courses' page type, but not its path.
        $this->set_page_url('/my/index.php');
        $this->assert_global_assistant(function () {
            return local_corolair_before_footer();
        });
    }

    /**
     * Excluded activities keep the global assistant off too, on the site home as in courses.
     *
     * @covers ::local_corolair_render_global_assistant
     * @return void
     */
    public function test_excluded_activities_keep_it_off(): void {
        global $SITE;

        $this->resetAfterTest();
        $this->learner_with_global_assistant([], [], ['excludedActivities' => ['forum'], 'hideOnRaisonExams' => true]);
        $forum = $this->getDataGenerator()->create_module('forum', ['course' => $SITE->id]);
        $this->set_activity_page($SITE, $forum, 'forum');

        $this->assert_silent(function () {
            return local_corolair_before_footer();
        });
    }

    /**
     * A Raison exam keeps the global assistant off in a course without its own assistant.
     *
     * @covers ::local_corolair_render_global_assistant
     * @return void
     */
    public function test_raison_exam_keeps_it_off(): void {
        $this->resetAfterTest();
        $this->setAdminUser();
        set_config('apikey', 'org_test.realsecret', 'local_corolair');
        $course = $this->getDataGenerator()->create_course();
        $created = \local_corolair\external\create_exam_placement::execute(
            (int)$course->id,
            (int)$this->section_id($course, 1),
            $this->raison_tool_type(),
            'Final exam'
        );
        $this->learner_with_global_assistant();
        $this->set_activity_page($course, (object)['cmid' => $created['coursemoduleid']], 'lti');

        $this->assert_silent(function () {
            return local_corolair_before_footer();
        });
    }

    /**
     * A page shown in a popup never gets it.
     *
     * @covers ::local_corolair_render_global_assistant
     * @return void
     */
    public function test_popup_keeps_it_off(): void {
        global $PAGE;

        $this->resetAfterTest();
        $this->learner_with_global_assistant();
        $this->set_page_url('/my/index.php');
        $PAGE->set_pagelayout('popup');

        $this->assert_silent(function () {
            return local_corolair_before_footer();
        });
    }

    /**
     * The plugin's own pages, which embed Raison already, never get it.
     *
     * @covers ::local_corolair_render_global_assistant
     * @return void
     */
    public function test_own_pages_keep_it_off(): void {
        $this->resetAfterTest();
        $this->learner_with_global_assistant();
        $this->set_page_url('/local/corolair/trainer.php');

        $this->assert_silent(function () {
            return local_corolair_before_footer();
        });
    }

    /**
     * Before accepting the site policy, nothing about the person is used, whatever Raison said.
     *
     * @covers ::local_corolair_render_global_assistant
     * @return void
     */
    public function test_pending_site_policy_keeps_it_off(): void {
        global $USER;

        $this->resetAfterTest();
        $this->learner_with_global_assistant();
        set_config('sitepolicy', 'https://example.com/policy.html');
        $USER->policyagreed = 0;
        $this->set_page_url('/my/index.php');

        $this->assert_silent(function () {
            return local_corolair_before_footer();
        });
    }

    /**
     * A guest never gets it.
     *
     * @covers ::local_corolair_render_global_assistant
     * @return void
     */
    public function test_guest_never_gets_it(): void {
        $this->resetAfterTest();
        $this->learner_with_global_assistant();
        $this->setGuestUser();
        $this->seed_global_yes(guest_user());
        $this->set_page_url('/my/index.php');

        $this->assert_silent(function () {
            return local_corolair_before_footer();
        });
    }

    /**
     * A backend without the course list route has no global assistant.
     *
     * @covers ::local_corolair_render_global_assistant
     * @return void
     */
    public function test_backend_without_the_list_has_no_global_assistant(): void {
        $this->resetAfterTest();
        set_config('apikey', 'org_test.realsecret', 'local_corolair');
        widget_course_list::allows(0, 'org_test.realsecret', function () {
            return ['response' => json_encode(['message' => 'Not Found']), 'errno' => 0, 'httpstatus' => 404];
        });
        $user = $this->getDataGenerator()->create_user();
        $this->setUser($user);
        $this->seed_global_yes($user);
        $this->set_page_url('/my/index.php');

        $this->assert_silent(function () {
            return local_corolair_before_footer();
        });
    }
}

<?php
/**
 * Plugin Name: Promenade Homeowners
 * Description: Event and interactive seat booking system for Promenade Homeowners.
 * Version: 1.2.0
 * Author: Promenade Homeowners
 * Requires at least: 6.0
 * Requires PHP: 7.4
 */
if (!defined('ABSPATH')) exit;

final class Promenade_Bookings {
    const VERSION='1.2.0';
    private static $instance;
    private $events;
    private $seats;
    private $bookings;
    private $guests;

    public static function instance(){ return self::$instance ?: (self::$instance=new self()); }
    private function __construct(){
        global $wpdb;
        $this->events=$wpdb->prefix.'pb_events';
        $this->seats=$wpdb->prefix.'pb_seats';
        $this->bookings=$wpdb->prefix.'pb_bookings';
        $this->guests=$wpdb->prefix.'pb_guests';
        register_activation_hook(__FILE__,[$this,'activate']);
        add_action('init',[$this,'init']);
        add_action('admin_menu',[$this,'admin_menu']);
        add_action('admin_post_pb_save_event',[$this,'save_event']);
        add_action('admin_post_pb_delete_event',[$this,'delete_event']);
        add_action('admin_post_pb_cancel_booking',[$this,'cancel_booking']);
        add_action('admin_post_pb_export_csv',[$this,'export_csv']);
        add_action('admin_post_nopriv_pb_make_booking',[$this,'make_booking']);
        add_action('admin_post_pb_make_booking',[$this,'make_booking']);
        add_action('wp_ajax_pb_seat_status',[$this,'seat_status']);
        add_action('wp_ajax_nopriv_pb_seat_status',[$this,'seat_status']);
        add_shortcode('promenade_home',[$this,'home_shortcode']);
        add_shortcode('promenade_events',[$this,'events_shortcode']);
        add_shortcode('promenade_booking',[$this,'booking_shortcode']);
        add_shortcode('promenade_booking_lookup',[$this,'lookup_shortcode']);
    }

    public function activate(){
        global $wpdb;
        require_once ABSPATH.'wp-admin/includes/upgrade.php';
        $charset=$wpdb->get_charset_collate();
        dbDelta("CREATE TABLE {$this->events} (
          id bigint unsigned NOT NULL AUTO_INCREMENT,
          title varchar(190) NOT NULL,
          event_date datetime NOT NULL,
          venue varchar(190) NOT NULL DEFAULT 'Sports Hub',
          description text NULL,
          booking_open datetime NULL,
          booking_close datetime NULL,
          status varchar(20) NOT NULL DEFAULT 'draft',
          created_at datetime NOT NULL,
          PRIMARY KEY(id)
        ) $charset;");
        dbDelta("CREATE TABLE {$this->seats} (
          id bigint unsigned NOT NULL AUTO_INCREMENT,
          event_id bigint unsigned NOT NULL,
          table_no int NOT NULL,
          seat_no int NOT NULL,
          x decimal(7,3) NOT NULL,
          y decimal(7,3) NOT NULL,
          shape varchar(20) NOT NULL DEFAULT 'rect',
          enabled tinyint(1) NOT NULL DEFAULT 1,
          PRIMARY KEY(id), UNIQUE KEY event_seat(event_id,table_no,seat_no), KEY event_id(event_id)
        ) $charset;");
        dbDelta("CREATE TABLE {$this->bookings} (
          id bigint unsigned NOT NULL AUTO_INCREMENT,
          event_id bigint unsigned NOT NULL,
          reference varchar(20) NOT NULL,
          contact_name varchar(190) NOT NULL,
          email varchar(190) NOT NULL,
          phone varchar(60) NULL,
          notes text NULL,
          status varchar(20) NOT NULL DEFAULT 'confirmed',
          created_at datetime NOT NULL,
          PRIMARY KEY(id), UNIQUE KEY reference(reference), KEY event_id(event_id)
        ) $charset;");
        dbDelta("CREATE TABLE {$this->guests} (
          id bigint unsigned NOT NULL AUTO_INCREMENT,
          booking_id bigint unsigned NOT NULL,
          event_id bigint unsigned NOT NULL,
          seat_id bigint unsigned NOT NULL,
          guest_name varchar(190) NOT NULL,
          dietary text NULL,
          accessibility text NULL,
          PRIMARY KEY(id), UNIQUE KEY live_seat(event_id,seat_id), KEY booking_id(booking_id)
        ) $charset;");
        $this->create_pages();
        update_option('pb_version',self::VERSION);
    }

    private function create_pages(){
        $pages=[
          'home'=>['Promenade Homeowners','[promenade_home]'],
          'events'=>['Upcoming Events','[promenade_events]'],
          'book-a-seat'=>['Book a Seat','[promenade_booking]'],
          'find-booking'=>['Find My Booking','[promenade_booking_lookup]']
        ];
        $created=[];
        foreach($pages as $slug=>$p){
            $page=get_page_by_path($slug);
            if(!$page){
                $id=wp_insert_post(['post_title'=>$p[0],'post_name'=>$slug,'post_content'=>$p[1],'post_status'=>'publish','post_type'=>'page']);
                if(!is_wp_error($id)) $created[$slug]=(int)$id;
            } else {
                $created[$slug]=(int)$page->ID;
            }
        }
        if(!empty($created['home'])){
            update_option('show_on_front','page');
            update_option('page_on_front',$created['home']);
        }
    }

    public function init(){
        wp_register_style('pb-style',plugins_url('assets/style.css',__FILE__),[],self::VERSION);
        wp_register_script('pb-app',plugins_url('assets/app.js',__FILE__),[],self::VERSION,true);
    }

    private function enqueue(){
        wp_enqueue_style('pb-style'); wp_enqueue_script('pb-app');
        wp_localize_script('pb-app','PB_DATA',['ajax'=>admin_url('admin-ajax.php'),'nonce'=>wp_create_nonce('pb_seats')]);
    }

    public function admin_menu(){
        add_menu_page('Promenade Homeowners','Promenade Homeowners','manage_options','promenade-bookings',[$this,'admin_dashboard'],'dashicons-tickets-alt',26);
        add_submenu_page('promenade-bookings','Events','Events','manage_options','promenade-bookings-events',[$this,'admin_events']);
        add_submenu_page('promenade-bookings','Bookings','Bookings','manage_options','promenade-bookings-list',[$this,'admin_bookings']);
        add_submenu_page('promenade-bookings','Reports','Reports','manage_options','promenade-bookings-reports',[$this,'admin_reports']);
    }

    public function admin_dashboard(){
        global $wpdb;
        $events=(int)$wpdb->get_var("SELECT COUNT(*) FROM {$this->events}");
        $bookings=(int)$wpdb->get_var("SELECT COUNT(*) FROM {$this->bookings} WHERE status='confirmed'");
        $guests=(int)$wpdb->get_var("SELECT COUNT(*) FROM {$this->guests}");
        echo '<div class="wrap"><h1>Promenade Homeowners</h1><div class="pb-admin-cards">';
        foreach([['Events',$events],['Confirmed bookings',$bookings],['Allocated seats',$guests]] as $c) echo '<div><strong>'.esc_html($c[1]).'</strong><span>'.esc_html($c[0]).'</span></div>';
        echo '</div><p>Use <strong>Events</strong> to create an event, then publish it so residents can select seats.</p><p><a class="button button-primary" href="'.esc_url(admin_url('admin.php?page=promenade-bookings-events')).'">Manage events</a></p></div>';
    }

    public function admin_events(){
        global $wpdb;
        $edit=isset($_GET['edit'])?(int)$_GET['edit']:0;
        $event=$edit?$wpdb->get_row($wpdb->prepare("SELECT * FROM {$this->events} WHERE id=%d",$edit)):null;
        $rows=$wpdb->get_results("SELECT e.*, (SELECT COUNT(*) FROM {$this->guests} g WHERE g.event_id=e.id) booked FROM {$this->events} e ORDER BY event_date DESC");
        echo '<div class="wrap"><h1>Events</h1>';
        echo '<h2>'.($event?'Edit event':'Create event').'</h2><form method="post" action="'.esc_url(admin_url('admin-post.php')).'">';
        wp_nonce_field('pb_save_event'); echo '<input type="hidden" name="action" value="pb_save_event"><input type="hidden" name="id" value="'.esc_attr($edit).'">';
        $val=function($k,$d='')use($event){return esc_attr($event?$event->$k:$d);};
        echo '<table class="form-table"><tr><th>Event name</th><td><input class="regular-text" required name="title" value="'.$val('title').'"></td></tr>';
        echo '<tr><th>Date and time</th><td><input type="datetime-local" required name="event_date" value="'.$val('event_date').'"></td></tr>';
        echo '<tr><th>Venue</th><td><input class="regular-text" name="venue" value="'.$val('venue','Sports Hub').'"></td></tr>';
        echo '<tr><th>Description</th><td><textarea class="large-text" rows="4" name="description">'.esc_textarea($event?$event->description:'').'</textarea></td></tr>';
        echo '<tr><th>Booking closes</th><td><input type="datetime-local" name="booking_close" value="'.$val('booking_close').'"></td></tr>';
        echo '<tr><th>Status</th><td><select name="status"><option value="draft" '.selected($event?$event->status:'draft','draft',false).'>Draft</option><option value="published" '.selected($event?$event->status:'','published',false).'>Published</option><option value="closed" '.selected($event?$event->status:'','closed',false).'>Closed</option></select></td></tr></table>';
        submit_button($event?'Update event':'Create event'); echo '</form><hr><h2>Existing events</h2><table class="widefat striped"><thead><tr><th>Event</th><th>Date</th><th>Status</th><th>Seats booked</th><th>Actions</th></tr></thead><tbody>';
        foreach($rows as $r){
            $bookurl=add_query_arg('event',$r->id,get_permalink(get_page_by_path('book-a-seat')));
            echo '<tr><td><strong>'.esc_html($r->title).'</strong><br>'.esc_html($r->venue).'</td><td>'.esc_html(wp_date('j M Y, g:i a',strtotime($r->event_date))).'</td><td>'.esc_html(ucfirst($r->status)).'</td><td>'.(int)$r->booked.'</td><td><a href="'.esc_url(admin_url('admin.php?page=promenade-bookings-events&edit='.$r->id)).'">Edit</a> | <a target="_blank" href="'.esc_url($bookurl).'">View booking page</a> | <a onclick="return confirm(\'Delete this event and all its bookings?\')" href="'.esc_url(wp_nonce_url(admin_url('admin-post.php?action=pb_delete_event&id='.$r->id),'pb_delete_event_'.$r->id)).'">Delete</a></td></tr>';
        }
        echo '</tbody></table></div>';
    }

    public function save_event(){
        if(!current_user_can('manage_options')) wp_die('Not allowed'); check_admin_referer('pb_save_event');
        global $wpdb; $id=(int)($_POST['id']??0);
        $data=['title'=>sanitize_text_field($_POST['title']??''),'event_date'=>sanitize_text_field($_POST['event_date']??''),'venue'=>sanitize_text_field($_POST['venue']??''),'description'=>sanitize_textarea_field($_POST['description']??''),'booking_close'=>sanitize_text_field($_POST['booking_close']??'')?:null,'status'=>in_array($_POST['status']??'draft',['draft','published','closed'],true)?$_POST['status']:'draft'];
        if($id){ $wpdb->update($this->events,$data,['id'=>$id]); }
        else { $data['created_at']=current_time('mysql'); $wpdb->insert($this->events,$data); $id=(int)$wpdb->insert_id; $this->seed_seats($id); }
        wp_safe_redirect(admin_url('admin.php?page=promenade-bookings-events&edit='.$id.'&saved=1')); exit;
    }

    public function delete_event(){
        if(!current_user_can('manage_options')) wp_die('Not allowed'); $id=(int)($_GET['id']??0); check_admin_referer('pb_delete_event_'.$id);
        global $wpdb; foreach([$this->guests,$this->bookings,$this->seats,$this->events] as $t) $wpdb->delete($t,[$t===$this->events?'id':'event_id'=>$id]);
        wp_safe_redirect(admin_url('admin.php?page=promenade-bookings-events')); exit;
    }

    private function seed_seats($event_id){
        global $wpdb;
        // x/y are percentage positions based on the supplied Sports Hub floor plan.
        $tables=[
          1=>[18,14,6,'round'],2=>[36,14,6,'round'],3=>[64,14,6,'round'],4=>[82,14,6,'round'],
          5=>[18,31,8,'rect'],6=>[36,31,6,'rect'],7=>[64,31,8,'rect'],8=>[82,31,8,'rect'],
          9=>[18,47,8,'rect'],10=>[36,47,6,'rect'],11=>[64,47,6,'rect'],12=>[82,47,8,'rect'],
          13=>[18,63,6,'rect'],14=>[36,63,6,'rect'],15=>[64,63,8,'rect'],16=>[82,63,8,'rect'],
          17=>[18,79,6,'rect'],18=>[36,79,7,'rect'],19=>[64,79,6,'rect'],20=>[82,79,8,'rect']
        ];
        foreach($tables as $tn=>$t){ [$cx,$cy,$count,$shape]=$t; for($s=1;$s<=$count;$s++){
            $angle=(2*M_PI*($s-1)/$count)-M_PI/2; $rx=$shape==='round'?7:8; $ry=$shape==='round'?6:5.5;
            $wpdb->insert($this->seats,['event_id'=>$event_id,'table_no'=>$tn,'seat_no'=>$s,'x'=>$cx+cos($angle)*$rx,'y'=>$cy+sin($angle)*$ry,'shape'=>$shape,'enabled'=>1]);
        }}
    }

    public function home_shortcode(){
        $this->enqueue();
        global $wpdb;
        $events_page=get_permalink(get_page_by_path('events'));
        $booking_page=get_permalink(get_page_by_path('book-a-seat'));
        $lookup_page=get_permalink(get_page_by_path('find-booking'));
        $rows=$wpdb->get_results($wpdb->prepare(
            "SELECT e.*, 
            (SELECT COUNT(*) FROM {$this->guests} g WHERE g.event_id=e.id) booked,
            (SELECT COUNT(*) FROM {$this->seats} s WHERE s.event_id=e.id AND s.enabled=1) capacity
            FROM {$this->events} e
            WHERE e.status='published' AND e.event_date >= %s
            ORDER BY e.event_date ASC LIMIT 3",
            current_time('mysql')
        ));
        ob_start();
        echo '<div class="pb-site-shell">';
        echo '<nav class="pb-site-nav" aria-label="Promenade Homeowners navigation">';
        echo '<a class="pb-brand" href="'.esc_url(home_url('/')).'"><span class="pb-brand-mark">PH</span><span><strong>Promenade Homeowners</strong><small>Community events and bookings</small></span></a>';
        echo '<div class="pb-nav-links"><a href="'.esc_url(home_url('/')).'">Home</a><a href="'.esc_url($events_page).'">Events</a><a href="'.esc_url($lookup_page).'">Find My Booking</a></div></nav>';
        echo '<section class="pb-home-hero"><div class="pb-home-copy"><span class="pb-eyebrow">Welcome to your community website</span><h1>Promenade Homeowners</h1><p>Discover upcoming events, reserve your table seats and keep track of your bookings—all in one easy place.</p><div class="pb-hero-actions"><a class="pb-button pb-button-large" href="'.esc_url($events_page).'">View upcoming events</a><a class="pb-button pb-button-secondary pb-button-large" href="'.esc_url($lookup_page).'">Find my booking</a></div></div><div class="pb-home-panel"><strong>Simple seat booking</strong><span>Choose your event</span><span>Select your exact seat</span><span>Receive your booking reference</span></div></section>';
        echo '<section class="pb-home-section"><div class="pb-section-heading"><div><span class="pb-eyebrow">What’s on</span><h2>Upcoming events</h2></div><a href="'.esc_url($events_page).'">See all events →</a></div>';
        if(!$rows){
            echo '<div class="pb-empty-state"><h3>No events are open yet</h3><p>Please check back soon for new Promenade Homeowners activities.</p></div>';
        } else {
            echo '<div class="pb-home-events">';
            foreach($rows as $r){
                $url=add_query_arg('event',$r->id,$booking_page);
                $available=max(0,(int)$r->capacity-(int)$r->booked);
                echo '<article class="pb-home-event"><div class="pb-event-top"><div class="pb-date"><strong>'.esc_html(wp_date('j',strtotime($r->event_date))).'</strong><small>'.esc_html(wp_date('M',strtotime($r->event_date))).'</small></div><span class="pb-seat-count">'.esc_html($available).' seats available</span></div><h3>'.esc_html($r->title).'</h3><p class="pb-event-meta">'.esc_html(wp_date('l j F Y, g:i a',strtotime($r->event_date))).'<br>'.esc_html($r->venue).'</p><p>'.esc_html(wp_trim_words($r->description,22)).'</p><a class="pb-button" href="'.esc_url($url).'">Book seats</a></article>';
            }
            echo '</div>';
        }
        echo '</section>';
        echo '<section class="pb-home-features"><article><span>📅</span><h3>See what’s coming up</h3><p>View all published community events in one clear list.</p></article><article><span>🪑</span><h3>Choose your own seat</h3><p>Select an available table and exact seat from the Sports Hub plan.</p></article><article><span>🔎</span><h3>Find your booking</h3><p>Use your confirmation reference whenever you need your booking details.</p></article></section>';
        echo '<footer class="pb-site-footer"><strong>Promenade Homeowners</strong><span>Community events made easier.</span></footer>';
        echo '</div>';
        return ob_get_clean();
    }

    public function events_shortcode(){
        $this->enqueue(); global $wpdb;
        $rows=$wpdb->get_results($wpdb->prepare("SELECT e.*, (SELECT COUNT(*) FROM {$this->guests} g WHERE g.event_id=e.id) booked, (SELECT COUNT(*) FROM {$this->seats} s WHERE s.event_id=e.id AND s.enabled=1) capacity FROM {$this->events} e WHERE status='published' AND event_date >= %s ORDER BY event_date",current_time('mysql')));
        ob_start(); echo '<div class="pb-wrap"><div class="pb-hero"><h1>Upcoming Events</h1><p>Choose an event and reserve your exact table seat.</p></div><div class="pb-event-grid">';
        if(!$rows) echo '<p>No events are currently open for booking.</p>';
        foreach($rows as $r){ $url=add_query_arg('event',$r->id,get_permalink(get_page_by_path('book-a-seat'))); echo '<article class="pb-event-card"><div class="pb-date">'.esc_html(wp_date('j',strtotime($r->event_date))).'<small>'.esc_html(wp_date('M',strtotime($r->event_date))).'</small></div><div><h2>'.esc_html($r->title).'</h2><p><strong>'.esc_html(wp_date('l j F Y, g:i a',strtotime($r->event_date))).'</strong><br>'.esc_html($r->venue).'</p><p>'.esc_html(wp_trim_words($r->description,24)).'</p><p>'.(int)$r->booked.' of '.(int)$r->capacity.' seats booked</p><a class="pb-button" href="'.esc_url($url).'">Choose seats</a></div></article>'; }
        echo '</div></div>'; return ob_get_clean();
    }

    public function booking_shortcode(){
        $this->enqueue(); global $wpdb; $id=(int)($_GET['event']??0);
        if(!$id) return '<div class="pb-notice">Please choose an event from the Events page.</div>';
        $event=$wpdb->get_row($wpdb->prepare("SELECT * FROM {$this->events} WHERE id=%d AND status='published'",$id));
        if(!$event) return '<div class="pb-notice">This event is not available for booking.</div>';
        $seats=$wpdb->get_results($wpdb->prepare("SELECT s.*, g.guest_name FROM {$this->seats} s LEFT JOIN {$this->guests} g ON g.seat_id=s.id AND g.event_id=s.event_id WHERE s.event_id=%d AND s.enabled=1 ORDER BY s.table_no,s.seat_no",$id));
        $tables=[]; foreach($seats as $s){$tables[$s->table_no]['shape']=$s->shape;$tables[$s->table_no]['seats'][]=$s;}
        ob_start();
        echo '<div class="pb-wrap" data-pb-event="'.$id.'"><div class="pb-hero"><h1>'.esc_html($event->title).'</h1><p>'.esc_html(wp_date('l j F Y, g:i a',strtotime($event->event_date))).' · '.esc_html($event->venue).'</p></div>';
        if(isset($_GET['error'])) echo '<div class="pb-error">'.esc_html(wp_unslash($_GET['error'])).'</div>';
        echo '<div class="pb-booking-layout"><section class="pb-map-section"><div class="pb-map-heading"><div><h2>Choose your table and seat</h2><p>All 20 Sports Hub tables are shown below. Click any available numbered chair.</p></div><div class="pb-legend"><span><i class="available"></i>Available</span><span><i class="selected"></i>Your selection</span><span><i class="booked"></i>Booked</span></div></div><div class="pb-floor-scroll"><div class="pb-floor"><div class="pb-zone pb-kitchen">Kitchen</div><div class="pb-zone pb-pool">Pool Tables</div><div class="pb-zone pb-bar">Bar</div><div class="pb-zone pb-stage">Stage / Lounge</div>';
        foreach($tables as $tn=>$t){
            $first=$t['seats'][0]; $cx=array_sum(array_map(fn($s)=>(float)$s->x,$t['seats']))/count($t['seats']); $cy=array_sum(array_map(fn($s)=>(float)$s->y,$t['seats']))/count($t['seats']);
            echo '<div class="pb-table '.esc_attr($t['shape']).'" style="left:'.$cx.'%;top:'.$cy.'%"><b>'.$tn.'</b></div>';
            foreach($t['seats'] as $s){ $booked=!empty($s->guest_name); echo '<button type="button" class="pb-seat '.($booked?'is-booked':'').'" style="left:'.esc_attr($s->x).'%;top:'.esc_attr($s->y).'%" data-seat="'.(int)$s->id.'" data-label="Table '.(int)$s->table_no.', Seat '.(int)$s->seat_no.'" '.disabled($booked,true,false).' aria-label="Table '.(int)$s->table_no.' seat '.(int)$s->seat_no.($booked?', booked':', available').'">'.(int)$s->seat_no.'</button>'; }
        }
        echo '</div></div></section><aside class="pb-panel"><h2>Your seats</h2><div id="pb-selected-list"><p>No seats selected.</p></div><form method="post" action="'.esc_url(admin_url('admin-post.php')).'" id="pb-booking-form">';
        wp_nonce_field('pb_make_booking'); echo '<input type="hidden" name="action" value="pb_make_booking"><input type="hidden" name="event_id" value="'.$id.'"><input type="hidden" name="seat_ids" id="pb-seat-ids"><label>Your name<input required name="contact_name" autocomplete="name"></label><label>Email<input required type="email" name="email" autocomplete="email"></label><label>Phone<input name="phone" autocomplete="tel"></label><div id="pb-guests"></div><label>General booking notes<textarea name="notes" rows="3"></textarea></label><button class="pb-button pb-full" type="submit">Confirm booking</button><p class="pb-small">Seats are confirmed when this form is submitted. Another person may book a seat first, so please complete the form promptly.</p></form></aside></div></div>';
        return ob_get_clean();
    }

    public function make_booking(){
        check_admin_referer('pb_make_booking'); global $wpdb;
        $event_id=(int)($_POST['event_id']??0); $seat_ids=array_values(array_unique(array_filter(array_map('intval',explode(',',sanitize_text_field($_POST['seat_ids']??''))))));
        $contact=sanitize_text_field($_POST['contact_name']??''); $email=sanitize_email($_POST['email']??'');
        if(!$event_id||!$seat_ids||!$contact||!is_email($email)) $this->booking_error($event_id,'Please select at least one seat and complete your contact details.');
        $event=$wpdb->get_row($wpdb->prepare("SELECT * FROM {$this->events} WHERE id=%d AND status='published'",$event_id));
        if(!$event) $this->booking_error($event_id,'This event is no longer available.');
        $placeholders=implode(',',array_fill(0,count($seat_ids),'%d')); $args=array_merge([$event_id],$seat_ids);
        $valid=$wpdb->get_results($wpdb->prepare("SELECT * FROM {$this->seats} WHERE event_id=%d AND id IN ($placeholders) AND enabled=1",...$args));
        if(count($valid)!==count($seat_ids)) $this->booking_error($event_id,'One or more selected seats are invalid.');
        $taken=(int)$wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$this->guests} WHERE event_id=%d AND seat_id IN ($placeholders)",...$args));
        if($taken) $this->booking_error($event_id,'Sorry, one of those seats has just been booked. Please choose again.');
        $reference='PB'.strtoupper(wp_generate_password(7,false,false));
        $wpdb->query('START TRANSACTION');
        $ok=$wpdb->insert($this->bookings,['event_id'=>$event_id,'reference'=>$reference,'contact_name'=>$contact,'email'=>$email,'phone'=>sanitize_text_field($_POST['phone']??''),'notes'=>sanitize_textarea_field($_POST['notes']??''),'status'=>'confirmed','created_at'=>current_time('mysql')]);
        $booking_id=(int)$wpdb->insert_id;
        if(!$ok){$wpdb->query('ROLLBACK');$this->booking_error($event_id,'The booking could not be saved.');}
        foreach($valid as $i=>$seat){
            $name=sanitize_text_field($_POST['guest_name'][$seat->id]??($i===0?$contact:'')); if(!$name)$name='Guest '.($i+1);
            $ok=$wpdb->insert($this->guests,['booking_id'=>$booking_id,'event_id'=>$event_id,'seat_id'=>$seat->id,'guest_name'=>$name,'dietary'=>sanitize_textarea_field($_POST['dietary'][$seat->id]??''),'accessibility'=>sanitize_textarea_field($_POST['accessibility'][$seat->id]??'')]);
            if(!$ok){$wpdb->query('ROLLBACK');$this->booking_error($event_id,'A selected seat was booked by someone else. Please choose again.');}
        }
        $wpdb->query('COMMIT');
        $seat_text=[]; foreach($valid as $s)$seat_text[]="Table {$s->table_no}, Seat {$s->seat_no}";
        $subject='Booking confirmed: '.$event->title;
        $body="Hello {$contact},\n\nYour booking is confirmed.\n\nEvent: {$event->title}\nDate: ".wp_date('l j F Y, g:i a',strtotime($event->event_date))."\nVenue: {$event->venue}\nSeats: ".implode('; ',$seat_text)."\nReference: {$reference}\n\nPlease keep this reference.\n";
        wp_mail($email,$subject,$body,['Content-Type: text/plain; charset=UTF-8']);
        $url=add_query_arg(['pb_confirmed'=>1,'ref'=>$reference],get_permalink(get_page_by_path('find-booking'))); wp_safe_redirect($url); exit;
    }

    private function booking_error($event_id,$msg){ $url=add_query_arg(['event'=>$event_id,'error'=>$msg],get_permalink(get_page_by_path('book-a-seat'))); wp_safe_redirect($url); exit; }

    public function lookup_shortcode(){
        $this->enqueue(); global $wpdb; $ref=sanitize_text_field($_GET['ref']??''); ob_start();
        echo '<div class="pb-wrap"><div class="pb-hero"><h1>'.(isset($_GET['pb_confirmed'])?'Booking confirmed':'Find my booking').'</h1></div>';
        if($ref){ $b=$wpdb->get_row($wpdb->prepare("SELECT b.*,e.title,e.event_date,e.venue FROM {$this->bookings} b JOIN {$this->events} e ON e.id=b.event_id WHERE b.reference=%s",$ref)); if($b){$gs=$wpdb->get_results($wpdb->prepare("SELECT g.*,s.table_no,s.seat_no FROM {$this->guests} g JOIN {$this->seats} s ON s.id=g.seat_id WHERE g.booking_id=%d",$b->id)); echo '<div class="pb-confirm"><h2>'.esc_html($b->title).'</h2><p><strong>Reference:</strong> '.esc_html($b->reference).'</p><p>'.esc_html(wp_date('l j F Y, g:i a',strtotime($b->event_date))).'<br>'.esc_html($b->venue).'</p><table><thead><tr><th>Guest</th><th>Seat</th><th>Dietary</th></tr></thead><tbody>';foreach($gs as $g)echo '<tr><td>'.esc_html($g->guest_name).'</td><td>Table '.(int)$g->table_no.', Seat '.(int)$g->seat_no.'</td><td>'.esc_html($g->dietary?:'—').'</td></tr>';echo '</tbody></table></div>';}else echo '<div class="pb-error">Booking not found.</div>'; }
        echo '<form class="pb-lookup" method="get"><label>Booking reference<input required name="ref" value="'.esc_attr($ref).'" placeholder="PBXXXXXXX"></label><button class="pb-button">Find booking</button></form></div>'; return ob_get_clean();
    }

    public function seat_status(){ check_ajax_referer('pb_seats','nonce'); global $wpdb; $id=(int)($_GET['event']??0); $rows=$wpdb->get_col($wpdb->prepare("SELECT seat_id FROM {$this->guests} WHERE event_id=%d",$id)); wp_send_json_success(array_map('intval',$rows)); }

    public function admin_bookings(){
        global $wpdb; $event_id=(int)($_GET['event_id']??0); $events=$wpdb->get_results("SELECT id,title,event_date FROM {$this->events} ORDER BY event_date DESC");
        $where=$event_id?$wpdb->prepare('WHERE b.event_id=%d',$event_id):'';
        $rows=$wpdb->get_results("SELECT b.*,e.title,COUNT(g.id) seats FROM {$this->bookings} b JOIN {$this->events} e ON e.id=b.event_id LEFT JOIN {$this->guests} g ON g.booking_id=b.id $where GROUP BY b.id ORDER BY b.created_at DESC");
        echo '<div class="wrap"><h1>Bookings</h1><form method="get"><input type="hidden" name="page" value="promenade-bookings-list"><select name="event_id"><option value="0">All events</option>';foreach($events as $e)echo '<option value="'.$e->id.'" '.selected($event_id,$e->id,false).'>'.esc_html($e->title).'</option>';echo '</select> <button class="button">Filter</button></form><table class="widefat striped"><thead><tr><th>Reference</th><th>Event</th><th>Contact</th><th>Seats</th><th>Status</th><th>Action</th></tr></thead><tbody>';
        foreach($rows as $r)echo '<tr><td>'.esc_html($r->reference).'</td><td>'.esc_html($r->title).'</td><td>'.esc_html($r->contact_name).'<br><a href="mailto:'.esc_attr($r->email).'">'.esc_html($r->email).'</a></td><td>'.(int)$r->seats.'</td><td>'.esc_html($r->status).'</td><td>'.($r->status==='confirmed'?'<a onclick="return confirm(\'Cancel this booking and release its seats?\')" href="'.esc_url(wp_nonce_url(admin_url('admin-post.php?action=pb_cancel_booking&id='.$r->id),'pb_cancel_'.$r->id)).'">Cancel</a>':'—').'</td></tr>';
        echo '</tbody></table></div>';
    }

    public function cancel_booking(){ if(!current_user_can('manage_options'))wp_die('Not allowed');$id=(int)($_GET['id']??0);check_admin_referer('pb_cancel_'.$id);global $wpdb;$wpdb->delete($this->guests,['booking_id'=>$id]);$wpdb->update($this->bookings,['status'=>'cancelled'],['id'=>$id]);wp_safe_redirect(admin_url('admin.php?page=promenade-bookings-list'));exit; }

    public function admin_reports(){
        global $wpdb; $events=$wpdb->get_results("SELECT id,title,event_date FROM {$this->events} ORDER BY event_date DESC"); $id=(int)($_GET['event_id']??($events[0]->id??0));
        echo '<div class="wrap"><h1>Reports and printable seating plans</h1><form method="get"><input type="hidden" name="page" value="promenade-bookings-reports"><select name="event_id">';foreach($events as $e)echo '<option value="'.$e->id.'" '.selected($id,$e->id,false).'>'.esc_html($e->title).'</option>';echo '</select> <button class="button">Show</button> <a class="button" href="'.esc_url(wp_nonce_url(admin_url('admin-post.php?action=pb_export_csv&event_id='.$id),'pb_export_'.$id)).'">Download CSV</a> <button type="button" class="button" onclick="window.print()">Print</button></form>';
        if($id){$rows=$wpdb->get_results($wpdb->prepare("SELECT s.table_no,s.seat_no,g.guest_name,g.dietary,g.accessibility,b.contact_name,b.email,b.phone FROM {$this->seats} s LEFT JOIN {$this->guests} g ON g.seat_id=s.id LEFT JOIN {$this->bookings} b ON b.id=g.booking_id WHERE s.event_id=%d ORDER BY s.table_no,s.seat_no",$id));$cur=0;echo '<div class="pb-report">';foreach($rows as $r){if($cur!=$r->table_no){if($cur)echo '</tbody></table></section>'; $cur=$r->table_no;echo '<section><h2>Table '.$cur.'</h2><table class="widefat"><thead><tr><th>Seat</th><th>Guest</th><th>Dietary</th><th>Accessibility</th><th>Contact</th></tr></thead><tbody>';}echo '<tr><td>'.(int)$r->seat_no.'</td><td>'.esc_html($r->guest_name?:'Available').'</td><td>'.esc_html($r->dietary).'</td><td>'.esc_html($r->accessibility).'</td><td>'.esc_html($r->email).'</td></tr>';}if($cur)echo '</tbody></table></section>';echo '</div>';}
        echo '</div>';
    }

    public function export_csv(){ if(!current_user_can('manage_options'))wp_die('Not allowed');$id=(int)($_GET['event_id']??0);check_admin_referer('pb_export_'.$id);global $wpdb;$rows=$wpdb->get_results($wpdb->prepare("SELECT e.title,s.table_no,s.seat_no,g.guest_name,g.dietary,g.accessibility,b.reference,b.contact_name,b.email,b.phone FROM {$this->guests} g JOIN {$this->seats} s ON s.id=g.seat_id JOIN {$this->bookings} b ON b.id=g.booking_id JOIN {$this->events} e ON e.id=g.event_id WHERE g.event_id=%d ORDER BY s.table_no,s.seat_no",$id),ARRAY_A);header('Content-Type:text/csv');header('Content-Disposition:attachment; filename="promenade-bookings-'.$id.'.csv"');$out=fopen('php://output','w');if($rows){fputcsv($out,array_keys($rows[0]));foreach($rows as $r)fputcsv($out,$r);}fclose($out);exit; }
}
Promenade_Bookings::instance();
